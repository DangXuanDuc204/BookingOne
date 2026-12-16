<footer class="site-footer site-footer--tvlk" role="contentinfo">
    <div class="footer-top">
        <div class="container">
            <div class="footer-grid">

                <!-- Cột 1: Thương hiệu -->
                <div class="footer-col footer-brand">
                    <a href="<?= BASE_URL ?>" class="footer-logo" aria-label="BookingOne Trang chủ">
                        <i class="fa-solid fa-hotel" aria-hidden="true"></i>
                        <span>Booking<strong>One</strong></span>
                    </a>
                    <p>Nền tảng tìm kiếm và đặt phòng khách sạn, resort, homestay và biệt thự trên toàn quốc.</p>
                    <a href="<?= BASE_URL ?>hop-tac.php" class="footer-partner-cta">
                        <i class="fa-solid fa-handshake" aria-hidden="true"></i> Hợp tác với BookingOne
                    </a>
                    <?php
                    $socialChannels = [
                        ['env' => 'SOCIAL_FACEBOOK_URL',  'label' => 'Facebook',  'icon' => 'fa-brands fa-facebook-f'],
                        ['env' => 'SOCIAL_INSTAGRAM_URL', 'label' => 'Instagram', 'icon' => 'fa-brands fa-instagram'],
                        ['env' => 'SOCIAL_YOUTUBE_URL',   'label' => 'YouTube',   'icon' => 'fa-brands fa-youtube'],
                        ['env' => 'SOCIAL_TIKTOK_URL',    'label' => 'TikTok',    'icon' => 'fa-brands fa-tiktok'],
                    ];
                    $activeSocials = [];
                    foreach ($socialChannels as $ch) {
                        $u = trim((string)(getenv($ch['env']) ?: ($_ENV[$ch['env']] ?? '')));
                        if ($u !== '' && filter_var($u, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $u)) {
                            $ch['url'] = $u;
                            $activeSocials[] = $ch;
                        }
                    }
                    if (!empty($activeSocials)):
                    ?>
                    <div class="footer-social">
                        <?php foreach ($activeSocials as $ch): ?>
                        <a href="<?= e($ch['url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e($ch['label']) ?>"><i class="<?= e($ch['icon']) ?>"></i></a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Cột 2: Khám phá -->
                <nav class="footer-col" aria-label="Khám phá lưu trú">
                    <h4>Khám phá</h4>
                    <ul>
                        <li><a href="<?= BASE_URL ?>khach-san.php?loai_hinh=<?= urlencode('Khách sạn') ?>">Khách sạn</a></li>
                        <li><a href="<?= BASE_URL ?>tim-kiem.php">Tất cả chỗ nghỉ</a></li>
                        <li><a href="<?= BASE_URL ?>goi-y-khach-san.php">Gợi ý thông minh</a></li>
                        <li><a href="<?= BASE_URL ?>uu-dai.php">Ưu đãi lưu trú</a></li>
                        <li><a href="<?= BASE_URL ?>khach-san-da-xem.php">Chỗ nghỉ đã xem</a></li>
                        <li><a href="<?= BASE_URL ?>yeu-thich.php">Danh sách yêu thích</a></li>
                    </ul>
                </nav>

                <!-- Cột 3: Hỗ trợ -->
                <nav class="footer-col" aria-label="Hỗ trợ khách hàng">
                    <h4>Hỗ trợ</h4>
                    <ul>
                        <li><a href="<?= BASE_URL ?>ho-tro.php">Trung tâm hỗ trợ</a></li>
                        <li><a href="<?= BASE_URL ?>lien-he.php">Liên hệ</a></li>
                        <li><a href="<?= BASE_URL ?>chinh-sach-huy.php">Chính sách hủy phòng</a></li>
                        <li><a href="<?= BASE_URL ?>chinh-sach-bao-mat.php">Chính sách bảo mật</a></li>
                        <li><a href="<?= BASE_URL ?>dieu-khoan-su-dung.php">Điều khoản sử dụng</a></li>
                    </ul>
                </nav>

                <!-- Cột 4: Về BookingOne -->
                <nav class="footer-col" aria-label="Về BookingOne">
                    <h4>Về BookingOne</h4>
                    <ul>
                        <li><a href="<?= BASE_URL ?>ve-chung-toi.php">Về chúng tôi</a></li>
                        <li><a href="<?= BASE_URL ?>hop-tac.php">Hợp tác với chúng tôi</a></li>
                        <li><a href="<?= BASE_URL ?>diem-thuong.php">Điểm thưởng</a></li>
                        <li><a href="<?= BASE_URL ?>ma-giam-gia.php">Mã giảm giá</a></li>
                    </ul>
                </nav>

                <!-- Cột 5: Liên hệ -->
                <div class="footer-col">
                    <h4>Liên hệ</h4>
                    <ul class="footer-contact">
                        <li><i class="fa-solid fa-location-dot" aria-hidden="true"></i> 123 Nguyễn Huệ, Q.1, TP.HCM</li>
                        <li><i class="fa-solid fa-phone" aria-hidden="true"></i> 1900 1234</li>
                        <li><i class="fa-solid fa-envelope" aria-hidden="true"></i> support@bookingone.vn</li>
                        <li><i class="fa-solid fa-clock" aria-hidden="true"></i> 24/7 – Hỗ trợ mọi lúc</li>
                    </ul>
                </div>

            </div>
        </div>
    </div>

    <div class="footer-bottom">
        <div class="container">
            <p>&copy; <?= date('Y') ?> <?= SITE_NAME ?>. Bảo lưu mọi quyền.</p>
            <p>Đặt phòng trực tuyến minh bạch · Hỗ trợ khách hàng 24/7</p>
        </div>
    </div>
</footer>

<!-- JS (version bust cache) -->
<script src="<?= asset('assets/js/main.js') ?>?v=<?= filemtime(__DIR__ . '/../assets/js/main.js') ?>"></script>
<script src="<?= asset('assets/js/bookingone-date-utils.js') ?>?v=<?= filemtime(__DIR__ . '/../assets/js/bookingone-date-utils.js') ?>"></script>

<?php require_once __DIR__ . '/chat-widget.php'; ?>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    'use strict';
    function ensureSkipTarget() {
        if (document.getElementById('mainContent')) return;
        var target = document.querySelector('main, .tv-hero-shell, .tvl-list-hero, .hotel-detail-page, .booking-page, .user-page, .simple-page, .review-page, section');
        if (target) {
            target.id = 'mainContent';
            if (!target.hasAttribute('tabindex')) target.setAttribute('tabindex', '-1');
        }
    }
    function fmtVn(iso) {
        if (!iso || typeof iso !== 'string') return '';
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso.trim());
        return m ? (m[3] + '/' + m[2] + '/' + m[1]) : iso;
    }
    function syncWrap(wrap) {
        if (!wrap) return;
        var inp = wrap.querySelector('input[type="date"]');
        var disp = wrap.querySelector('.bo-date-vi-display');
        if (inp && disp) disp.textContent = fmtVn(inp.value);
    }
    function syncAll(root) {
        (root || document).querySelectorAll('.bo-date-vi-wrap').forEach(syncWrap);
    }
    function init() {
        ensureSkipTarget();
        document.querySelectorAll('.bo-date-vi-wrap').forEach(function (wrap) {
            var inp = wrap.querySelector('input[type="date"]');
            if (!inp) return;
            syncWrap(wrap);
            var onUpdate = function () {
                var scope = inp.closest('form') || document;
                syncAll(scope);
                setTimeout(function () { syncAll(scope); }, 0);
            };
            inp.addEventListener('input', onUpdate);
            inp.addEventListener('change', onUpdate);
            inp.addEventListener('click', function () {
                if (typeof inp.showPicker === 'function') {
                    try { inp.showPicker(); } catch (e) {}
                }
            });
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
</script>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    'use strict';
    // [BC174 WR-NFR-002] Universal CSP-safe delegated UI bindings (0 inline on*= / javascript: URLs)
    document.addEventListener('click', function (e) {
        var backBtn = e.target && e.target.closest ? e.target.closest('[data-action="history-back"]') : null;
        if (backBtn) {
            e.preventDefault();
            if (window.history && window.history.length > 1) {
                window.history.back();
            } else {
                window.location.href = backBtn.getAttribute('data-fallback-url') || '/';
            }
            return;
        }
        var printBtn = e.target && e.target.closest ? e.target.closest('[data-action="window-print"]') : null;
        if (printBtn) {
            e.preventDefault();
            window.print();
            return;
        }
        var presetBtn = e.target && e.target.closest ? e.target.closest('.tvl-price-preset[data-min-price]') : null;
        if (presetBtn) {
            var pf = presetBtn.closest('form');
            if (pf) {
                var minEl = pf.querySelector('[name="min_price"]');
                var maxEl = pf.querySelector('[name="max_price"]');
                if (minEl) minEl.value = presetBtn.dataset.minPrice || '';
                if (maxEl) maxEl.value = presetBtn.dataset.maxPrice || '';
                pf.submit();
            }
            return;
        }
        var cClick = e.target && e.target.closest ? e.target.closest('[data-confirm-click]') : null;
        if (cClick) {
            var cMsg = cClick.getAttribute('data-confirm-click') || 'Bạn chắc chắn muốn thực hiện thao tác này?';
            if (!window.confirm(cMsg)) {
                e.preventDefault();
                e.stopImmediatePropagation();
                return;
            }
        }
    });

    document.addEventListener('change', function (e) {
        var el = e.target;
        if (!el) return;
        if (el.getAttribute && el.getAttribute('data-auto-submit') === '1') {
            var fm = el.form || (el.closest ? el.closest('form') : null);
            if (fm) fm.submit();
            return;
        }
        if (el.getAttribute && el.getAttribute('data-nav-select') === '1') {
            if (el.value) window.location.href = el.value;
            return;
        }
        var parentSel = el.getAttribute ? el.getAttribute('data-toggle-parent-sel') : null;
        var parentCls = el.getAttribute ? el.getAttribute('data-toggle-parent-class') : null;
        if (parentSel && parentCls && el.closest) {
            var box = el.closest(parentSel);
            if (box) box.classList.toggle(parentCls, !!el.checked);
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        var confirmMsg = form.getAttribute('data-confirm-submit');
        if (confirmMsg && !window.confirm(confirmMsg)) {
            e.preventDefault();
        }
    });

    var lockedForms = [];

    function getSubmitButtons(form, extraBtn) {
        var list = Array.prototype.slice.call(
            form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]')
        );
        if (extraBtn && list.indexOf(extraBtn) === -1) list.push(extraBtn);
        return list;
    }

    function unlockForm(form) {
        if (!form) return;
        if (form._boCustUnlockTimer) {
            clearTimeout(form._boCustUnlockTimer);
            form._boCustUnlockTimer = null;
        }
        form.removeAttribute('data-bo-cust-submitting');
        form.removeAttribute('aria-busy');
        form.querySelectorAll('input[data-bo-submitter-mirror="1"]').forEach(function (el) {
            if (el.parentNode) el.parentNode.removeChild(el);
        });
        var btns = form._boCustLockedBtns || getSubmitButtons(form);
        btns.forEach(function (btn) {
            if (!btn || btn.dataset.boCustGuard !== '1') return;
            if (btn.tagName === 'INPUT') {
                if (typeof btn.dataset.boCustOrigVal === 'string') btn.value = btn.dataset.boCustOrigVal;
            } else if (typeof btn.dataset.boCustOrigHtml === 'string') {
                btn.innerHTML = btn.dataset.boCustOrigHtml;
            }
            btn.disabled = btn.dataset.boCustOrigDis === '1';
            btn.removeAttribute('aria-disabled');
            btn.removeAttribute('aria-busy');
            delete btn.dataset.boCustGuard;
        });
        form._boCustLockedBtns = null;
        form._boCustLastSubmitter = null;
        var idx = lockedForms.indexOf(form);
        if (idx !== -1) lockedForms.splice(idx, 1);
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('button[type="submit"], button:not([type]), input[type="submit"]');
        if (!btn) return;
        var form = btn.form || btn.closest('form');
        if (form) form._boCustLastSubmitter = btn;
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM') return;
        if ((form.getAttribute('method') || '').toLowerCase() !== 'post') return;
        if (form.hasAttribute('data-bo-double-submit-guard') || form.dataset.boDoubleSubmitAttached === '1') return;
        if (form.getAttribute('data-no-lock') === '1') return;
        if ((form.getAttribute('target') || '').toLowerCase() === '_blank') return;
        if (e.defaultPrevented) return;
        if (typeof form.checkValidity === 'function' && !form.checkValidity()) return;
        if (form.getAttribute('data-bo-cust-submitting') === '1') {
            e.preventDefault();
            return;
        }

        form.setAttribute('data-bo-cust-submitting', '1');
        form.setAttribute('aria-busy', 'true');

        var submitter = e.submitter || form._boCustLastSubmitter || null;
        form.querySelectorAll('input[data-bo-submitter-mirror="1"]').forEach(function (el) {
            if (el.parentNode) el.parentNode.removeChild(el);
        });
        if (submitter && submitter.name && !submitter.disabled) {
            var mirror = document.createElement('input');
            mirror.type = 'hidden';
            mirror.name = submitter.name;
            mirror.value = submitter.value || '';
            mirror.setAttribute('data-bo-submitter-mirror', '1');
            form.appendChild(mirror);
        }

        var buttons = getSubmitButtons(form, submitter);
        var primaryBtn = (submitter && buttons.indexOf(submitter) !== -1) ? submitter : (buttons[0] || null);
        form._boCustLockedBtns = buttons;

        buttons.forEach(function (btn) {
            if (btn.dataset.boCustGuard === '1') return;
            btn.dataset.boCustGuard = '1';
            btn.dataset.boCustOrigDis = btn.disabled ? '1' : '0';
            if (btn.tagName === 'INPUT') {
                btn.dataset.boCustOrigVal = btn.value;
                if (btn === primaryBtn) btn.value = 'Đang xử lý...';
            } else {
                btn.dataset.boCustOrigHtml = btn.innerHTML;
                if (btn === primaryBtn) {
                    btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Đang xử lý...';
                }
            }
            btn.disabled = true;
            btn.setAttribute('aria-disabled', 'true');
            btn.setAttribute('aria-busy', 'true');
        });

        if (lockedForms.indexOf(form) === -1) lockedForms.push(form);
        if (form._boCustUnlockTimer) clearTimeout(form._boCustUnlockTimer);
        form._boCustUnlockTimer = setTimeout(function () { unlockForm(form); }, 12000);
    });

    window.addEventListener('pageshow', function () {
        lockedForms.slice().forEach(unlockForm);
    });
})();
</script>
<div id="boNavProgress" class="bo-nav-progress" aria-hidden="true"></div>
<button type="button" id="boBackToTop" class="bo-back-to-top" aria-label="Lên đầu trang" title="Lên đầu trang">
    <i class="fa-solid fa-chevron-up" aria-hidden="true"></i>
</button>
<script nonce="<?= htmlspecialchars(boCspNonce(), ENT_QUOTES, 'UTF-8') ?>">
(function () {
    'use strict';
    // 1. Thanh tiến trình chuyển trang mượt mà (Top Progress Bar)
    var bar = document.getElementById('boNavProgress');
    var progTimer = null;
    function startProgress() {
        if (!bar) return;
        if (progTimer) clearInterval(progTimer);
        bar.classList.add('is-active');
        bar.style.width = '24%';
        var pct = 24;
        progTimer = setInterval(function () {
            pct += (92 - pct) * 0.14;
            bar.style.width = pct.toFixed(1) + '%';
            if (pct >= 91) clearInterval(progTimer);
        }, 180);
    }
    function resetProgress() {
        if (!bar) return;
        if (progTimer) clearInterval(progTimer);
        bar.classList.remove('is-active');
        bar.style.width = '0';
    }
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
        if (!a) return;
        var href = a.getAttribute('href') || '';
        if (!href || href.charAt(0) === '#' || href.indexOf('javascript:') === 0 || href.indexOf('mailto:') === 0 || href.indexOf('tel:') === 0) return;
        if (a.hasAttribute('download') || (a.getAttribute('target') || '').toLowerCase() === '_blank') return;
        try {
            var u = new URL(a.href, window.location.href);
            if (u.origin === window.location.origin && u.href !== window.location.href) {
                startProgress();
            }
        } catch (err) {}
    });
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || form.tagName !== 'FORM' || e.defaultPrevented) return;
        if ((form.getAttribute('target') || '').toLowerCase() === '_blank') return;
        if (typeof form.checkValidity === 'function' && !form.checkValidity()) return;
        startProgress();
    });
    window.addEventListener('pageshow', resetProgress);

    // 2. Nút Lên đầu trang (Back-to-Top) gọn nhẹ, không đè nút chat
    var btt = document.getElementById('boBackToTop');
    if (btt) {
        var bttTick = false;
        var syncBtt = function () {
            bttTick = false;
            var y = window.scrollY || document.documentElement.scrollTop || 0;
            if (y > 420) btt.classList.add('is-visible');
            else btt.classList.remove('is-visible');
        };
        window.addEventListener('scroll', function () {
            if (!bttTick) {
                bttTick = true;
                window.requestAnimationFrame(syncBtt);
            }
        }, { passive: true });
        btt.addEventListener('click', function () {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        });
        syncBtt();
    }

    // 3. Smart Link Prefetch khi di chuột vào thẻ khách sạn / trang khám phá (tối đa 6 link/trang)
    var prefetched = Object.create(null);
    var prefetchCount = 0;
    var hoverTimer = null;
    var saveData = navigator.connection && (navigator.connection.saveData || /2g/.test(navigator.connection.effectiveType || ''));
    if (!saveData) {
        var isPrefetchable = function (a) {
            if (!a || !a.href || a.hasAttribute('download') || (a.getAttribute('target') || '') === '_blank') return false;
            try {
                var u = new URL(a.href, window.location.href);
                if (u.origin !== window.location.origin || u.href === window.location.href) return false;
                return /(chi-tiet-khach-san\.php|tim-kiem\.php|goi-y-khach-san\.php|uu-dai\.php|khach-san\.php)/.test(u.pathname);
            } catch (err) {
                return false;
            }
        };
        document.addEventListener('mouseover', function (e) {
            if (prefetchCount >= 6) return;
            var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
            if (!isPrefetchable(a) || prefetched[a.href]) return;
            var targetUrl = a.href;
            clearTimeout(hoverTimer);
            hoverTimer = setTimeout(function () {
                if (prefetched[targetUrl] || prefetchCount >= 6) return;
                prefetched[targetUrl] = true;
                prefetchCount++;
                var link = document.createElement('link');
                link.rel = 'prefetch';
                link.as = 'document';
                link.href = targetUrl;
                document.head.appendChild(link);
            }, 90);
        }, { passive: true });
    }
})();
</script>
</body>
</html>
