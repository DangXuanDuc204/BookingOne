/**
 * assets/js/bookingone-date-utils.js
 * Shared pure-calendar business-date utilities for BookingOne (Asia/Ho_Chi_Minh, UTC+07:00).
 *
 * Eliminates UTC-midnight bugs (never calls Date.prototype.toISOString() on local dates),
 * provides strict Gregorian ISO-8601 validation (rejecting 2027-02-29, accepting 2028-02-29),
 * exact calendar night computation across month-end / year-end / leap-year boundaries,
 * Vietnamese dd/mm/yyyy formatting while keeping YYYY-MM-DD backend values,
 * and automatic 00:00 +07:00 midnight rollover guards on search & booking forms.
 */
(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        var api = factory();
        root.BookingOneDateUtils = api;
        if (typeof document !== 'undefined') {
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', function () {
                    api.initAllStayDateForms();
                });
            } else {
                api.initAllStayDateForms();
            }
        }
    }
}(typeof globalThis !== 'undefined' ? globalThis : (typeof window !== 'undefined' ? window : this), function () {
    'use strict';

    var BUSINESS_TZ   = 'Asia/Ho_Chi_Minh';
    var VN_OFFSET_MS  = 7 * 60 * 60 * 1000;
    var MS_PER_DAY    = 24 * 60 * 60 * 1000;
    var DEFAULT_MAX_NIGHTS = 365;

    function pad2(n) {
        return n < 10 ? '0' + n : String(n);
    }

    function pad4(n) {
        var s = String(n);
        while (s.length < 4) s = '0' + s;
        return s;
    }

    /**
     * Strict ISO-8601 date parser (YYYY-MM-DD).
     * Rejects impossible calendar dates such as 2027-02-29, 2026-04-31, 2026-13-01.
     */
    function parseIsoDate(value) {
        if (typeof value !== 'string') return null;
        var s = value.trim();
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s);
        if (!m) return null;
        var year  = parseInt(m[1], 10);
        var month = parseInt(m[2], 10);
        var day   = parseInt(m[3], 10);
        if (month < 1 || month > 12 || day < 1 || day > 31) return null;
        var utcMs = Date.UTC(year, month - 1, day);
        var dt    = new Date(utcMs);
        if (dt.getUTCFullYear() !== year || (dt.getUTCMonth() + 1) !== month || dt.getUTCDate() !== day) {
            return null;
        }
        return {
            year: year,
            month: month,
            day: day,
            iso: pad4(year) + '-' + pad2(month) + '-' + pad2(day),
            utcMs: utcMs,
            dayOfWeek: dt.getUTCDay() // 0=Sun, 1=Mon, ..., 5=Fri, 6=Sat
        };
    }

    function isValidIsoDate(value) {
        return parseIsoDate(value) !== null;
    }

    /**
     * Resolve current business date (YYYY-MM-DD) in Asia/Ho_Chi_Minh (+07:00).
     * Accepts optional Date, ISO YYYY-MM-DD, or ISO datetime string (for testing / midnight rollover).
     */
    function todayIso(referenceNow) {
        if (typeof referenceNow === 'string') {
            var trimmed = referenceNow.trim();
            var direct = parseIsoDate(trimmed);
            if (direct) return direct.iso;
            // Parse datetime string: if explicit timezone suffix (Z or +/-HH:MM), convert to +07:00
            if (/(?:Z|[+-]\d{2}:?\d{2})$/i.test(trimmed)) {
                var parsedUtc = new Date(trimmed);
                if (!isNaN(parsedUtc.getTime())) {
                    var shifted = new Date(parsedUtc.getTime() + VN_OFFSET_MS);
                    return pad4(shifted.getUTCFullYear()) + '-' + pad2(shifted.getUTCMonth() + 1) + '-' + pad2(shifted.getUTCDate());
                }
            }
            // Naive YYYY-MM-DD HH:mm:ss assumed already in Asia/Ho_Chi_Minh
            var naiveMatch = /^(\d{4}-\d{2}-\d{2})[ T]\d{2}:\d{2}(?::\d{2})?$/.exec(trimmed);
            if (naiveMatch) {
                var naiveDate = parseIsoDate(naiveMatch[1]);
                if (naiveDate) return naiveDate.iso;
            }
        }
        var d = (referenceNow instanceof Date && !isNaN(referenceNow.getTime())) ? referenceNow : new Date();
        var vn = new Date(d.getTime() + VN_OFFSET_MS);
        return pad4(vn.getUTCFullYear()) + '-' + pad2(vn.getUTCMonth() + 1) + '-' + pad2(vn.getUTCDate());
    }

    function addDays(isoStr, days) {
        var parsed = parseIsoDate(isoStr);
        if (!parsed || typeof days !== 'number' || !isFinite(days)) return null;
        var dt = new Date(parsed.utcMs + Math.trunc(days) * MS_PER_DAY);
        return pad4(dt.getUTCFullYear()) + '-' + pad2(dt.getUTCMonth() + 1) + '-' + pad2(dt.getUTCDate());
    }

    function tomorrowIso(referenceNow) {
        return addDays(todayIso(referenceNow), 1);
    }

    function formatVnDate(isoStr, fallback) {
        var fb = typeof fallback === 'string' ? fallback : '';
        var parsed = parseIsoDate(isoStr);
        if (!parsed) {
            if (typeof isoStr === 'string') {
                var m = /^(\d{4}-\d{2}-\d{2})[ T]\d{2}:\d{2}/.exec(isoStr.trim());
                if (m) parsed = parseIsoDate(m[1]);
            }
        }
        if (!parsed) return fb;
        return pad2(parsed.day) + '/' + pad2(parsed.month) + '/' + pad4(parsed.year);
    }

    function computeNights(checkinIso, checkoutIso) {
        var ci = parseIsoDate(checkinIso);
        var co = parseIsoDate(checkoutIso);
        if (!ci || !co || co.utcMs <= ci.utcMs) return 0;
        return Math.round((co.utcMs - ci.utcMs) / MS_PER_DAY);
    }

    /**
     * Unified weekend rule matching price-functions.php & datetime-functions.php:
     * Friday night (5) & Saturday night (6).
     */
    function isWeekendNight(isoStr) {
        var parsed = parseIsoDate(isoStr);
        if (!parsed) return false;
        return parsed.dayOfWeek === 5 || parsed.dayOfWeek === 6;
    }

    function defaultStayDates(referenceNow, checkinOffsetDays, nights) {
        var today  = todayIso(referenceNow);
        var offset = typeof checkinOffsetDays === 'number' && checkinOffsetDays > 0 ? Math.trunc(checkinOffsetDays) : 0;
        var n      = typeof nights === 'number' && nights > 0 ? Math.trunc(nights) : 1;
        var ci     = addDays(today, offset);
        var co     = addDays(ci, n);
        return {
            today: today,
            checkin: ci,
            checkout: co,
            nights: n,
            checkinVn: formatVnDate(ci),
            checkoutVn: formatVnDate(co)
        };
    }

    function validateStayRange(checkinIso, checkoutIso, options) {
        var opts = options || {};
        var allowPast = Boolean(opts.allowPastCheckin);
        var maxNights = typeof opts.maxNights === 'number' ? opts.maxNights : DEFAULT_MAX_NIGHTS;
        var today = todayIso(opts.referenceToday);
        var errors = [];
        var reason = 'ok';

        var ci = parseIsoDate(checkinIso);
        var co = parseIsoDate(checkoutIso);

        if (!ci) {
            errors.push('Ngày nhận phòng không hợp lệ (phải là ngày lịch có thực).');
            reason = 'invalid_checkin';
        }
        if (!co) {
            errors.push('Ngày trả phòng không hợp lệ (phải là ngày lịch có thực).');
            if (reason === 'ok') reason = 'invalid_checkout';
        }

        var nights = 0;
        if (ci && co) {
            if (!allowPast && ci.iso < today) {
                errors.push('Ngày nhận phòng (' + formatVnDate(ci.iso) + ') không thể ở trong quá khứ (hôm nay là ' + formatVnDate(today) + ').');
                reason = 'past_checkin';
            }
            if (co.iso <= ci.iso) {
                errors.push('Ngày trả phòng (' + formatVnDate(co.iso) + ') phải sau ngày nhận phòng (' + formatVnDate(ci.iso) + ') ít nhất 1 đêm.');
                if (reason === 'ok') reason = 'checkout_not_after_checkin';
            } else {
                nights = Math.round((co.utcMs - ci.utcMs) / MS_PER_DAY);
                if (maxNights > 0 && nights > maxNights) {
                    errors.push('Số đêm lưu trú (' + nights + ' đêm) vượt quá giới hạn tối đa ' + maxNights + ' đêm.');
                    if (reason === 'ok') reason = 'exceeds_max_nights';
                }
            }
        }

        var valid = errors.length === 0;
        return {
            valid: valid,
            reason: valid ? 'ok' : reason,
            errors: errors,
            message: valid ? '' : errors.join(' '),
            today: today,
            checkin: ci ? ci.iso : null,
            checkout: co ? co.iso : null,
            checkinVn: ci ? formatVnDate(ci.iso) : '',
            checkoutVn: co ? formatVnDate(co.iso) : '',
            nights: valid ? nights : 0
        };
    }

    /**
     * [BC163] Dynamic rolling calendar horizon [today, today + horizonDays - 1] in Asia/Ho_Chi_Minh.
     * Note: checkout on dayMaxCheckout (= horizonEnd + 1) covers final night horizonEnd validly.
     */
    function rollingHorizonWindow(referenceNow, horizonDays) {
        var today = todayIso(referenceNow);
        var days  = (typeof horizonDays === 'number' && isFinite(horizonDays))
            ? Math.max(1, Math.min(365, Math.trunc(horizonDays)))
            : 365;
        var end   = addDays(today, days - 1);
        var maxCo = addDays(end, 1);
        return {
            today: today,
            horizonDays: days,
            horizonStart: today,
            horizonEnd: end,
            horizonStartVn: formatVnDate(today),
            horizonEndVn: formatVnDate(end),
            dayMaxCheckout: maxCo,
            dayMaxCheckoutVn: formatVnDate(maxCo)
        };
    }

    /**
     * [BC163] Evaluate stay [checkin, checkout) against a calendar max date (half-open night interval).
     */
    function checkStayAgainstHorizon(checkinIso, checkoutIso, calendarMaxIso, options) {
        var base = validateStayRange(checkinIso, checkoutIso, options);
        var maxParsed = parseIsoDate(calendarMaxIso);
        var maxIso = maxParsed ? maxParsed.iso : null;
        if (!base.valid) {
            return Object.assign({}, base, {
                withinHorizon: false,
                calendarMaxDate: maxIso,
                lastStayNight: null,
                overflowNights: []
            });
        }
        var stayNights = [];
        for (var i = 0; i < base.nights; i++) {
            stayNights.push(addDays(base.checkin, i));
        }
        var lastNight = stayNights.length ? stayNights[stayNights.length - 1] : null;
        if (!maxIso) {
            return Object.assign({}, base, {
                withinHorizon: false,
                reason: 'missing_calendar_horizon',
                message: 'Hạng phòng chưa có dữ liệu cửa sổ lịch tương lai hợp lệ.',
                calendarMaxDate: null,
                lastStayNight: lastNight,
                overflowNights: stayNights
            });
        }
        var overflow = stayNights.filter(function (n) { return n > maxIso; });
        var within = overflow.length === 0;
        return Object.assign({}, base, {
            withinHorizon: within,
            reason: within ? 'ok' : 'exceeds_calendar_horizon',
            message: within
                ? ''
                : ('Khoảng lưu trú có ' + overflow.length + ' đêm vượt quá ranh giới lịch mở bán hiện tại (' + formatVnDate(maxIso) + ').'),
            calendarMaxDate: maxIso,
            lastStayNight: lastNight,
            overflowNights: overflow
        });
    }

    function msUntilNextVnMidnight(referenceNow) {
        var d = (referenceNow instanceof Date && !isNaN(referenceNow.getTime())) ? referenceNow : new Date();
        var vnMs = d.getTime() + VN_OFFSET_MS;
        var elapsedToday = ((vnMs % MS_PER_DAY) + MS_PER_DAY) % MS_PER_DAY;
        return Math.max(1000, MS_PER_DAY - elapsedToday + 500);
    }

    // ── DOM form binding & midnight rollover registry ───────────────────────
    var boundForms = [];
    var lastBusinessToday = null;
    var rolloverTimerId = null;

    function updateFormDisplayIndicators(form, checkinEl, checkoutEl) {
        if (!form || !checkinEl || !checkoutEl) return;
        if (checkinEl.id) {
            var ciLabels = form.querySelectorAll('[data-bo-vn-date-for="' + checkinEl.id + '"]');
            ciLabels.forEach(function (el) {
                el.textContent = formatVnDate(checkinEl.value, '');
            });
        }
        if (checkoutEl.id) {
            var coLabels = form.querySelectorAll('[data-bo-vn-date-for="' + checkoutEl.id + '"]');
            coLabels.forEach(function (el) {
                el.textContent = formatVnDate(checkoutEl.value, '');
            });
        }
        var nights = computeNights(checkinEl.value, checkoutEl.value);
        var badgeSelectors = '[data-bo-nights-badge], #tvNightsPill, #lsNightsPill';
        form.querySelectorAll(badgeSelectors).forEach(function (badge) {
            if (nights > 0) {
                badge.textContent = nights + ' đêm';
            }
        });
    }

    function showOrClearFormDateError(form, message) {
        var box = form.querySelector('[data-bo-date-error-box]');
        if (!message) {
            if (box) {
                box.textContent = '';
                box.style.display = 'none';
            }
            return;
        }
        if (!box) {
            box = document.createElement('div');
            box.setAttribute('data-bo-date-error-box', '1');
            box.setAttribute('role', 'alert');
            box.style.cssText = 'margin:8px 0;padding:10px 14px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:13px;font-weight:600';
            form.insertBefore(box, form.firstChild);
        }
        box.textContent = message;
        box.style.display = 'block';
    }

    function syncDateConstraints(form, checkinEl, checkoutEl, options) {
        var opts = options || {};
        var today = todayIso();
        var tomorrow = addDays(today, 1);

        if (checkinEl.type === 'date') {
            checkinEl.min = today;
            if (!checkinEl.value && !checkoutEl.value) {
                checkinEl.value = today;
                checkoutEl.value = tomorrow;
            }
            if (opts.rollover && checkinEl.value && checkinEl.value < today) {
                checkinEl.value = today;
            }
            var effectiveCi = isValidIsoDate(checkinEl.value) && checkinEl.value >= today ? checkinEl.value : today;
            var minOut = addDays(effectiveCi, 1);
            checkoutEl.min = minOut;
            if (!checkoutEl.value || !isValidIsoDate(checkoutEl.value) || checkoutEl.value <= checkinEl.value) {
                checkoutEl.value = addDays(isValidIsoDate(checkinEl.value) ? checkinEl.value : today, 1);
            }
            checkinEl.setCustomValidity('');
            checkoutEl.setCustomValidity('');
            if (checkinEl.value && checkinEl.value < today) {
                checkinEl.setCustomValidity('Ngày nhận phòng không thể ở trong quá khứ (từ ' + formatVnDate(today) + ' trở đi).');
            }
            if (checkoutEl.value && checkinEl.value && checkoutEl.value <= checkinEl.value) {
                checkoutEl.setCustomValidity('Ngày trả phòng phải sau ngày nhận phòng ít nhất 1 đêm.');
            }
        }
        updateFormDisplayIndicators(form, checkinEl, checkoutEl);
    }

    function bindStayDateForm(form) {
        if (!form || form.dataset.boDateBound === '1') return false;
        var checkinEl  = form.querySelector('input[name="checkin"]');
        var checkoutEl = form.querySelector('input[name="checkout"]');
        if (!checkinEl || !checkoutEl) return false;

        var isVisiblePair = (checkinEl.type === 'date' && checkoutEl.type === 'date');
        var isBookingGuard = form.getAttribute('data-bo-booking-date-guard') === '1';
        if (!isVisiblePair && !isBookingGuard) return false;

        form.dataset.boDateBound = '1';

        if (isVisiblePair) {
            syncDateConstraints(form, checkinEl, checkoutEl, { rollover: false });

            checkinEl.addEventListener('change', function () {
                var today = todayIso();
                checkinEl.min = today;
                if (isValidIsoDate(checkinEl.value)) {
                    var minOut = addDays(checkinEl.value, 1);
                    checkoutEl.min = minOut;
                    if (!checkoutEl.value || !isValidIsoDate(checkoutEl.value) || checkoutEl.value <= checkinEl.value) {
                        checkoutEl.value = minOut;
                    }
                }
                if (checkinEl.value && checkinEl.value < today) {
                    checkinEl.setCustomValidity('Ngày nhận phòng không thể ở trong quá khứ (từ ' + formatVnDate(today) + ' trở đi).');
                } else {
                    checkinEl.setCustomValidity('');
                }
                checkoutEl.setCustomValidity('');
                showOrClearFormDateError(form, '');
                updateFormDisplayIndicators(form, checkinEl, checkoutEl);
            });

            checkoutEl.addEventListener('change', function () {
                if (checkinEl.value && checkoutEl.value && checkoutEl.value <= checkinEl.value) {
                    checkoutEl.setCustomValidity('Ngày trả phòng phải sau ngày nhận phòng ít nhất 1 đêm.');
                } else {
                    checkoutEl.setCustomValidity('');
                }
                showOrClearFormDateError(form, '');
                updateFormDisplayIndicators(form, checkinEl, checkoutEl);
            });
        }

        form.addEventListener('submit', function (e) {
            var res = validateStayRange(checkinEl.value, checkoutEl.value, { allowPastCheckin: false });
            if (!res.valid) {
                e.preventDefault();
                if (isVisiblePair) {
                    if (res.reason === 'past_checkin' || res.reason === 'invalid_checkin') {
                        checkinEl.setCustomValidity(res.message);
                        if (typeof checkinEl.reportValidity === 'function') checkinEl.reportValidity();
                    } else {
                        checkoutEl.setCustomValidity(res.message);
                        if (typeof checkoutEl.reportValidity === 'function') checkoutEl.reportValidity();
                    }
                } else {
                    showOrClearFormDateError(form, res.message + ' Vui lòng quay lại chọn lại ngày lưu trú hiện tại.');
                }
                return false;
            }
            if (isVisiblePair) {
                checkinEl.setCustomValidity('');
                checkoutEl.setCustomValidity('');
            }
            showOrClearFormDateError(form, '');
            return true;
        });

        boundForms.push({ form: form, checkinEl: checkinEl, checkoutEl: checkoutEl, isVisiblePair: isVisiblePair });
        return true;
    }

    function checkMidnightRollover() {
        var nowToday = todayIso();
        if (lastBusinessToday !== null && nowToday !== lastBusinessToday) {
            boundForms.forEach(function (entry) {
                if (entry.isVisiblePair) {
                    syncDateConstraints(entry.form, entry.checkinEl, entry.checkoutEl, { rollover: true });
                }
            });
        }
        lastBusinessToday = nowToday;
    }

    function scheduleMidnightRollover() {
        if (typeof window === 'undefined') return;
        if (rolloverTimerId !== null) {
            clearTimeout(rolloverTimerId);
            rolloverTimerId = null;
        }
        var delay = msUntilNextVnMidnight();
        rolloverTimerId = setTimeout(function () {
            checkMidnightRollover();
            scheduleMidnightRollover();
        }, Math.min(delay, 2147483647));
    }

    function initAllStayDateForms() {
        if (typeof document === 'undefined') return;
        lastBusinessToday = todayIso();
        document.querySelectorAll('form').forEach(function (form) {
            bindStayDateForm(form);
        });
        scheduleMidnightRollover();
        if (typeof document.addEventListener === 'function' && !document._boMidnightListenersAttached) {
            document._boMidnightListenersAttached = true;
            document.addEventListener('visibilitychange', function () {
                if (!document.hidden) checkMidnightRollover();
            });
            if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
                window.addEventListener('focus', checkMidnightRollover);
            }
        }
    }

    return {
        BUSINESS_TZ: BUSINESS_TZ,
        parseIsoDate: parseIsoDate,
        isValidIsoDate: isValidIsoDate,
        todayIso: todayIso,
        tomorrowIso: tomorrowIso,
        addDays: addDays,
        formatVnDate: formatVnDate,
        computeNights: computeNights,
        isWeekendNight: isWeekendNight,
        defaultStayDates: defaultStayDates,
        validateStayRange: validateStayRange,
        rollingHorizonWindow: rollingHorizonWindow,
        checkStayAgainstHorizon: checkStayAgainstHorizon,
        msUntilNextVnMidnight: msUntilNextVnMidnight,
        bindStayDateForm: bindStayDateForm,
        checkMidnightRollover: checkMidnightRollover,
        initAllStayDateForms: initAllStayDateForms
    };
}));
