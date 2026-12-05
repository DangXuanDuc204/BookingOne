/**
 * main.js - Booking Khach San
 */
document.addEventListener('DOMContentLoaded', function () {

    // Khai bao bien dung chung truoc
    var langBtn        = document.getElementById('langBtn');
    var langDropdownEl = document.getElementById('langDropdown');
    var tvAccountBtn   = document.getElementById('tvAccountBtn');
    var tvDropdown     = document.getElementById('tvDropdown');

    // 1. Mobile / Tablet Slide-over Navigation Drawer
    var hamburger      = document.getElementById('hamburger');
    var mobileDrawer   = document.getElementById('boMobileDrawer');
    var mobileBackdrop = document.getElementById('boMobileBackdrop');
    var drawerClose    = document.getElementById('boDrawerClose');

    function setMobileDrawer(open) {
        if (!mobileDrawer) return;
        mobileDrawer.classList.toggle('is-open', open);
        mobileDrawer.setAttribute('aria-hidden', String(!open));
        if (mobileBackdrop) {
            mobileBackdrop.classList.toggle('is-open', open);
            mobileBackdrop.setAttribute('aria-hidden', String(!open));
        }
        if (hamburger) {
            hamburger.classList.toggle('is-open', open);
            hamburger.setAttribute('aria-expanded', String(open));
        }
        document.body.style.overflow = open ? 'hidden' : '';
        if (open && drawerClose) {
            drawerClose.focus();
        } else if (!open && hamburger) {
            hamburger.focus();
        }
    }

    if (hamburger && mobileDrawer) {
        hamburger.addEventListener('click', function () {
            setMobileDrawer(!mobileDrawer.classList.contains('is-open'));
        });
        if (drawerClose) {
            drawerClose.addEventListener('click', function () {
                setMobileDrawer(false);
            });
        }
        if (mobileBackdrop) {
            mobileBackdrop.addEventListener('click', function () {
                setMobileDrawer(false);
            });
        }
        document.addEventListener('keydown', function (e) {
            if (!mobileDrawer.classList.contains('is-open')) return;
            if (e.key === 'Escape') {
                setMobileDrawer(false);
                return;
            }
            if (e.key === 'Tab') {
                var focusables = Array.prototype.slice.call(
                    mobileDrawer.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])')
                ).filter(function (el) { return el.offsetParent !== null; });
                if (focusables.length > 0) {
                    var first = focusables[0];
                    var last  = focusables[focusables.length - 1];
                    if (e.shiftKey && (document.activeElement === first || !mobileDrawer.contains(document.activeElement))) {
                        e.preventDefault();
                        last.focus();
                    } else if (!e.shiftKey && (document.activeElement === last || !mobileDrawer.contains(document.activeElement))) {
                        e.preventDefault();
                        first.focus();
                    }
                }
            }
        });
    }

    // 2. Traveloka account dropdown
    if (tvAccountBtn && tvDropdown) {

        // Mo/dong khi click nut
        tvAccountBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            var isOpen = tvDropdown.classList.toggle('open');
            tvAccountBtn.setAttribute('aria-expanded', String(isOpen));
            // Toggle class tren body de CSS mobile an header-right
            document.body.classList.toggle('tv-dropdown-open', isOpen);
            if (langDropdownEl) langDropdownEl.classList.remove('open');
        });

        // Event delegation: click vao link trong dropdown -> chuyen trang binh thuong
        tvDropdown.addEventListener('click', function (e) {
            var link = e.target.closest('a');
            if (link && link.href && link.href !== '#' && !link.href.endsWith('#')) {
                // Co href that -> dong dropdown, cho browser navigate
                tvDropdown.classList.remove('open');
                tvAccountBtn.setAttribute('aria-expanded', 'false');
                document.body.classList.remove('tv-dropdown-open');
                // KHONG preventDefault, KHONG stopPropagation -> browser tu navigate
                return;
            }
            // Neu khong phai link that thi chi stop bubble
            e.stopPropagation();
        });

        // Dong khi click ngoai
        document.addEventListener('click', function (e) {
            if (!tvAccountBtn.contains(e.target) && !tvDropdown.contains(e.target)) {
                tvDropdown.classList.remove('open');
                tvAccountBtn.setAttribute('aria-expanded', 'false');
                document.body.classList.remove('tv-dropdown-open');
            }
        });

        // Dong bang Escape
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && tvDropdown.classList.contains('open')) {
                tvDropdown.classList.remove('open');
                tvAccountBtn.setAttribute('aria-expanded', 'false');
                document.body.classList.remove('tv-dropdown-open');
            }
        });
    }

    // 3. Language dropdown
    var langText = langBtn ? langBtn.querySelector('.lang-text') : null;
    var langFlag = langBtn ? langBtn.querySelector('.lang-flag') : null;
    if (langBtn && langDropdownEl) {
        langBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            langDropdownEl.classList.toggle('open');
            if (tvDropdown) tvDropdown.classList.remove('open');
        });
        document.addEventListener('click', function (e) {
            if (!langBtn.contains(e.target) && !langDropdownEl.contains(e.target)) {
                langDropdownEl.classList.remove('open');
            }
        });
        // Lang options la <a> -> cho navigate binh thuong, chi dong dropdown
        langDropdownEl.addEventListener('click', function (e) {
            var opt = e.target.closest('.lang-option');
            if (!opt) return;
            langDropdownEl.classList.remove('open');
            // Neu la <a> thi browser tu navigate, khong can xu ly them
            if (opt.tagName === 'A') return;
            // Neu la button thi xu ly doi ngon ngu
            langDropdownEl.querySelectorAll('.lang-option').forEach(function (o) { o.classList.remove('lang-option--active'); });
            opt.classList.add('lang-option--active');
            var flag = opt.querySelector('span') ? opt.querySelector('span').textContent : '';
            var isVi = opt.textContent.includes('Viet') || opt.textContent.includes('Vi');
            if (langFlag) langFlag.textContent = flag;
            if (langText) langText.textContent = isVi ? 'VI' : 'EN';
        });
    }

    // 4. Guests & Rooms counter
    document.querySelectorAll('.search-field--guests').forEach(function (field) {
        var display  = field.querySelector('.guests-display');
        var dropdown = field.querySelector('.guests-dropdown');
        var applyBtn = field.querySelector('[id^="applyGuests"]');
        if (!display || !dropdown) return;
        display.addEventListener('click', function (e) {
            e.stopPropagation();
            document.querySelectorAll('.guests-dropdown.open').forEach(function (d) { if (d !== dropdown) d.classList.remove('open'); });
            dropdown.classList.toggle('open');
        });
        if (applyBtn) applyBtn.addEventListener('click', function () { dropdown.classList.remove('open'); });
    });
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.search-field--guests')) {
            document.querySelectorAll('.guests-dropdown.open').forEach(function (d) { d.classList.remove('open'); });
        }
    });
    document.querySelectorAll('.counter-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var targetId  = btn.dataset.target;
            var displayId = btn.dataset.display;
            var labelId   = btn.dataset.label;
            var action    = btn.dataset.action;
            var min       = parseInt(btn.dataset.min || '1', 10);
            var max       = parseInt(btn.dataset.max || '99', 10);
            var input     = document.getElementById(targetId);
            var display   = displayId ? document.getElementById(displayId) : null;
            var label     = labelId   ? document.getElementById(labelId)   : null;
            if (!input) return;
            var val = parseInt(input.value, 10) || 1;
            if (action === 'plus')  val = Math.min(val + 1, max);
            if (action === 'minus') val = Math.max(val - 1, min);
            input.value = val;
            if (display) display.textContent = val;
            if (label) {
                var form = btn.closest('form');
                if (form) {
                    var gInput = form.querySelector('input[name="guests"]');
                    var rInput = form.querySelector('input[name="rooms"]');
                    if (gInput && rInput) label.textContent = gInput.value + ' khách, ' + rInput.value + ' phòng';
                }
            }
        });
    });

    // 5. Date validation
    document.querySelectorAll('form').forEach(function (form) {
        var checkinEl  = form.querySelector('input[name="checkin"]');
        var checkoutEl = form.querySelector('input[name="checkout"]');
        if (!checkinEl || !checkoutEl) return;
        checkinEl.addEventListener('change', function () {
            if (!checkinEl.value) return;
            var d = new Date(checkinEl.value);
            if (isNaN(d.getTime())) return;
            d.setDate(d.getDate() + 1);
            var minOut = d.toISOString().split('T')[0];
            checkoutEl.min = minOut;
            if (checkoutEl.value <= checkinEl.value) checkoutEl.value = minOut;
        });
    });

    // 6. Sticky header shadow
    var siteHeader = document.getElementById('siteHeader');
    if (siteHeader) {
        window.addEventListener('scroll', function () {
            siteHeader.style.boxShadow = window.scrollY > 10 ? '0 2px 12px rgba(0,0,0,.10)' : '';
        }, { passive: true });
    }

    // 7. Smooth scroll anchor (chi cho anchor that su, khong phai link chuyen trang)
    document.querySelectorAll('a[href^="#"]').forEach(function (anchor) {
        anchor.addEventListener('click', function (e) {
            var id = this.getAttribute('href');
            if (!id || id === '#') return;
            var target = document.querySelector(id);
            if (target) {
                e.preventDefault();
                target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });

    // 8. Price preset buttons
    document.querySelectorAll('.price-preset').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = btn.closest('form');
            if (!form) return;
            var minInput = form.querySelector('input[name="min_price"]');
            var maxInput = form.querySelector('input[name="max_price"]');
            if (minInput) minInput.value = btn.dataset.min || '';
            if (maxInput) maxInput.value = btn.dataset.max || '';
            document.querySelectorAll('.price-preset').forEach(function (b) { b.classList.remove('active'); });
            btn.classList.add('active');
        });
    });

    // 9. Auto-submit filter radio
    var filterForm = document.getElementById('filterForm');
    if (filterForm) {
        filterForm.querySelectorAll('input[type="radio"]').forEach(function (radio) {
            radio.addEventListener('change', function () { filterForm.submit(); });
        });
    }

});
