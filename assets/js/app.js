/**
 * ReeferON DF — shared front-end helpers (English UI).
 * ID preview, zone/city pickers, GPS, photo capture, toasts + Undo.
 */

document.addEventListener('DOMContentLoaded', function () {
    initSidebarToggle();
    initNavSectionLazyLoading();
    initIdGenerator();
    initCascadingLocationSelector();
    initGpsCapture();
    initMapsLinkPaste();
    initImageUploadPreviews();
    initStoreFrontExifAutofill();
    initImageProcessingSubmitGuard();
    initIndianPhoneInputs();
    initLightbox();
    initLocationShare();
    initFlashToastsFromQuery();
    initPasswordToggles();
});

/** Show / hide password on login and password fields. */
function initPasswordToggles() {
    document.querySelectorAll('.password-field').forEach(function (wrap) {
        const input = wrap.querySelector('input');
        const btn = wrap.querySelector('.password-toggle');
        if (!input || !btn || btn.dataset.bound === '1') return;
        btn.dataset.bound = '1';
        btn.addEventListener('click', function () {
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.classList.toggle('is-visible', show);
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            btn.title = show ? 'Hide password' : 'Show password';
        });
    });
}

// -------------------------------------------------------------
// Toast messages + Undo button (profile / user / approval actions)
// -------------------------------------------------------------
/** Read CSRF token from the page meta tag (needed for Undo API). */
function getCsrfToken() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
}

function ensureToastStack() {
    let stack = document.getElementById('app-toast-stack');
    if (stack) return stack;
    stack = document.createElement('div');
    stack.id = 'app-toast-stack';
    stack.className = 'app-toast-stack';
    stack.setAttribute('aria-live', 'polite');
    document.body.appendChild(stack);
    return stack;
}

/**
 * @param {string} message
 * @param {{ undoToken?: string, variant?: 'success'|'danger', duration?: number, onUndo?: Function }} [opts]
 */
function showAppToast(message, opts) {
    opts = opts || {};
    const duration = typeof opts.duration === 'number' ? opts.duration : 10000;
    const stack = ensureToastStack();
    const toast = document.createElement('div');
    toast.className = 'app-toast' + (opts.variant === 'danger' ? ' is-danger' : '');
    toast.setAttribute('role', 'status');

    const msg = document.createElement('div');
    msg.className = 'app-toast-msg';
    msg.textContent = message;
    toast.appendChild(msg);

    let dismissed = false;
    let timer = null;

    const dismiss = function () {
        if (dismissed) return;
        dismissed = true;
        if (timer) clearTimeout(timer);
        toast.classList.remove('is-visible');
        toast.classList.add('is-leaving');
        setTimeout(function () {
            if (toast.parentNode) toast.parentNode.removeChild(toast);
        }, 240);
    };

    if (opts.undoToken) {
        const undoBtn = document.createElement('button');
        undoBtn.type = 'button';
        undoBtn.className = 'app-toast-undo';
        undoBtn.textContent = 'Undo';
        undoBtn.addEventListener('click', function () {
            if (dismissed) return;
            undoBtn.disabled = true;
            undoBtn.textContent = '…';
            fetch('api/undo_action.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    token: opts.undoToken,
                    csrf_token: getCsrfToken()
                })
            })
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                .then(function (res) {
                    if (!res.j || !res.j.success) {
                        undoBtn.disabled = false;
                        undoBtn.textContent = 'Undo';
                        showAppToast((res.j && res.j.error) || 'Undo failed', { variant: 'danger', duration: 4000 });
                        return;
                    }
                    dismiss();
                    showAppToast(res.j.message || 'Undone', { duration: 2500 });
                    const redirect = res.j.redirect;
                    setTimeout(function () {
                        if (redirect) {
                            window.location.href = redirect;
                        } else {
                            window.location.reload();
                        }
                    }, 450);
                })
                .catch(function () {
                    undoBtn.disabled = false;
                    undoBtn.textContent = 'Undo';
                    showAppToast('Undo failed. Try again.', { variant: 'danger', duration: 4000 });
                });
        });
        toast.appendChild(undoBtn);
    }

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'app-toast-close';
    closeBtn.setAttribute('aria-label', 'Dismiss');
    closeBtn.innerHTML = '&times;';
    closeBtn.addEventListener('click', dismiss);
    toast.appendChild(closeBtn);

    if (duration > 0) {
        const bar = document.createElement('div');
        bar.className = 'app-toast-bar';
        bar.style.animationDuration = duration + 'ms';
        toast.appendChild(bar);
        timer = setTimeout(dismiss, duration);
    }

    stack.appendChild(toast);
    requestAnimationFrame(function () {
        toast.classList.add('is-visible');
    });

    return { dismiss: dismiss };
}

function initFlashToastsFromQuery() {
    try {
        const params = new URLSearchParams(window.location.search);
        const undo = params.get('undo') || '';
        let shown = false;

        if (params.get('updated') === '1') {
            showAppToast('Profile updated', { undoToken: undo || undefined, variant: 'success' });
            shown = true;
        } else if (params.get('deleted') === '1') {
            showAppToast('Profile deleted', { undoToken: undo || undefined, variant: 'danger' });
            shown = true;
        } else if (params.get('ok')) {
            const okMsg = String(params.get('ok') || '').trim();
            if (okMsg) {
                const isDanger = params.get('toast') === 'danger' || /deleted/i.test(okMsg);
                showAppToast(okMsg, {
                    undoToken: undo || undefined,
                    variant: isDanger ? 'danger' : 'success',
                    duration: undo ? 12000 : 4500
                });
                shown = true;
            }
        } else if (params.get('edit_locked') === '1') {
            showAppToast('Edit locked again. Password will be required next time.', {
                undoToken: undo || undefined,
                variant: 'success',
                duration: undo ? 10000 : 4500
            });
            shown = true;
        } else if (params.get('edit_cancelled') === '1') {
            showAppToast('Edit request cancelled.', { variant: 'success', duration: 4000 });
            shown = true;
        } else if (params.get('edit_pending') === '1') {
            showAppToast('Remark sent for Super Admin approval.', { variant: 'success', duration: 4500 });
            shown = true;
        }

        // Prefer toast over inline success banner
        document.querySelectorAll('.app-flash-toast-only[data-app-flash]').forEach(function (el) {
            if (shown) {
                el.hidden = true;
                return;
            }
            const msg = String(el.getAttribute('data-app-flash') || '').trim();
            const variant = el.getAttribute('data-app-flash-variant') === 'danger' ? 'danger' : 'success';
            const elUndo = String(el.getAttribute('data-app-flash-undo') || undo || '').trim();
            if (msg) {
                showAppToast(msg, {
                    variant: variant,
                    undoToken: elUndo || undefined,
                    duration: elUndo ? 10000 : 4500
                });
                shown = true;
                el.hidden = true;
            }
            el.removeAttribute('data-app-flash');
            el.removeAttribute('data-app-flash-variant');
            el.removeAttribute('data-app-flash-undo');
        });

        if (!shown) return;

        params.delete('updated');
        params.delete('deleted');
        params.delete('undo');
        params.delete('ok');
        params.delete('edit_locked');
        params.delete('edit_cancelled');
        params.delete('edit_pending');
        const qs = params.toString();
        const clean = window.location.pathname + (qs ? '?' + qs : '') + window.location.hash;
        window.history.replaceState({}, '', clean);
    } catch (e) {
        /* ignore */
    }
}

window.showAppToast = showAppToast;

/** Active image stamp/analysis jobs — blocks form save while > 0 */
window.__imageProcessingCount = 0;

function beginImageProcessing() {
    window.__imageProcessingCount = (window.__imageProcessingCount || 0) + 1;
}

function endImageProcessing() {
    window.__imageProcessingCount = Math.max(0, (window.__imageProcessingCount || 0) - 1);
}

function isAnyImageProcessing() {
    if ((window.__imageProcessingCount || 0) > 0) return true;
    return !!document.querySelector('.upload-box.is-loading');
}

function imageFieldLabel(input) {
    const name = (input && input.name) || '';
    const map = {
        image_store_front: 'Store Front',
        image_new_store_front: 'Store Front (new outlet)',
        image_left_side: 'Freezer Full',
        image_right_side: 'Freezer Right Side',
        image_aadhar_card: 'Aadhaar Front',
        image_aadhar_back: 'Aadhaar Back',
        image_iot_device: 'IoT Device',
        image_sim: 'SIM',
        image_sim_back: 'SIM',
        image_freezer: 'Freezer photo',
    };
    return map[name] || 'Photo';
}

// -------------------------------------------------------------
// Camera / Location permission popups
// -------------------------------------------------------------
function ensurePermModal() {
    let modal = document.getElementById('perm-access-modal');
    if (modal) return modal;

    modal = document.createElement('div');
    modal.id = 'perm-access-modal';
    modal.className = 'perm-modal';
    modal.setAttribute('aria-hidden', 'true');
    modal.innerHTML = `
        <div class="perm-sheet" role="dialog" aria-modal="true" aria-labelledby="perm-title">
            <h3 id="perm-title">Permission required</h3>
            <p id="perm-body"></p>
            <ul id="perm-steps" hidden></ul>
            <div class="perm-actions">
                <button type="button" class="btn btn-secondary" id="perm-cancel">Not now</button>
                <button type="button" class="btn btn-primary" id="perm-allow">Allow</button>
            </div>
        </div>
    `;
    document.body.appendChild(modal);
    return modal;
}

function closePermModal() {
    const modal = document.getElementById('perm-access-modal');
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
}

/**
 * Show permission prompt. Resolves true if user taps Allow, false if cancel.
 * mode: 'ask' | 'denied'
 */
function showPermissionPopup(options) {
    const opts = options || {};
    const mode = opts.mode || 'ask';
    const title = opts.title || 'Permission required';
    const body = opts.body || 'Please allow access to continue.';
    const steps = opts.steps || [];
    const allowLabel = opts.allowLabel || (mode === 'denied' ? 'Try again' : 'Allow');
    const cancelLabel = opts.cancelLabel || 'Not now';

    const modal = ensurePermModal();
    const sheet = modal.querySelector('.perm-sheet');
    const titleEl = modal.querySelector('#perm-title');
    const bodyEl = modal.querySelector('#perm-body');
    const stepsEl = modal.querySelector('#perm-steps');
    const allowBtn = modal.querySelector('#perm-allow');
    const cancelBtn = modal.querySelector('#perm-cancel');

    sheet.classList.toggle('is-denied', mode === 'denied');
    titleEl.textContent = title;
    bodyEl.textContent = body;
    if (steps.length) {
        stepsEl.hidden = false;
        stepsEl.innerHTML = steps.map(function (s) { return '<li>' + s + '</li>'; }).join('');
    } else {
        stepsEl.hidden = true;
        stepsEl.innerHTML = '';
    }
    allowBtn.textContent = allowLabel;
    cancelBtn.textContent = cancelLabel;

    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');

    return new Promise(function (resolve) {
        const finish = function (ok) {
            allowBtn.onclick = null;
            cancelBtn.onclick = null;
            modal.onclick = null;
            closePermModal();
            resolve(ok);
        };
        allowBtn.onclick = function () { finish(true); };
        cancelBtn.onclick = function () { finish(false); };
        modal.onclick = function (e) {
            if (e.target === modal) finish(false);
        };
    });
}

async function queryBrowserPermission(name) {
    try {
        if (!navigator.permissions || !navigator.permissions.query) return 'prompt';
        const status = await navigator.permissions.query({ name: name });
        return status.state || 'prompt';
    } catch (e) {
        return 'prompt';
    }
}

function geoErrorMessage(err) {
    if (!err) return 'Unable to get location.';
    if (err.code === 1 || err.name === 'NotAllowedError') {
        return 'Location permission is blocked. Please allow Location for this site.';
    }
    if (err.code === 2) return 'GPS signal unavailable. Turn on Location / GPS and try again.';
    if (err.code === 3) return 'Location request timed out. Move outdoors and try again.';
    return err.message || 'Unable to get location.';
}

function cameraErrorMessage(err) {
    if (!err) return 'Unable to open camera.';
    const name = err.name || '';
    if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
        return 'Camera permission is blocked. Please allow Camera for this site.';
    }
    if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
        return 'No camera found on this device.';
    }
    if (name === 'NotReadableError' || name === 'TrackStartError') {
        return 'Camera is in use by another app. Close it and try again.';
    }
    return err.message || 'Unable to open camera.';
}

/**
 * Ask for location if needed. Returns true when we can call geolocation.
 */
async function ensureLocationPermission() {
    if (!navigator.geolocation) {
        await showPermissionPopup({
            mode: 'denied',
            title: 'Location not supported',
            body: 'This browser does not support GPS / location access.',
            allowLabel: 'OK',
            cancelLabel: 'Close'
        });
        return false;
    }

    const state = await queryBrowserPermission('geolocation');
    if (state === 'granted') return true;

    if (state === 'denied') {
        const retry = await showPermissionPopup({
            mode: 'denied',
            title: 'Allow Location',
            body: 'Location is blocked for this site. Enable it to save your current store location.',
            steps: [
                'Tap the lock / info icon in the browser address bar',
                'Set Location to Allow',
                'Reload the page, then tap Save my current location'
            ],
            allowLabel: 'I enabled it — Try again',
            cancelLabel: 'Cancel'
        });
        return retry;
    }

    // prompt — show our explain dialog, then browser prompt on Allow
    const ok = await showPermissionPopup({
        mode: 'ask',
        title: 'Allow Location access?',
        body: 'ReeferON needs your location only when you tap Save my current location (address / PIN auto-fill).',
        steps: [
            'Tap Allow on the next browser popup',
            'Keep Location / GPS ON on your phone'
        ],
        allowLabel: 'Allow Location',
        cancelLabel: 'Not now'
    });
    return ok;
}

/**
 * Ask for camera if needed. Returns true when getUserMedia may proceed.
 */
async function ensureCameraPermission() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        await showPermissionPopup({
            mode: 'denied',
            title: 'Camera not supported',
            body: 'This browser cannot open the camera. Try Chrome / Safari on your phone.',
            allowLabel: 'OK',
            cancelLabel: 'Close'
        });
        return false;
    }

    // Permissions API name varies: 'camera' (Chrome)
    const state = await queryBrowserPermission('camera');
    if (state === 'granted') return true;

    if (state === 'denied') {
        const retry = await showPermissionPopup({
            mode: 'denied',
            title: 'Allow Camera',
            body: 'Camera is blocked for this site. Enable it to capture Store Front and freezer photos.',
            steps: [
                'Tap the lock / info icon in the browser address bar',
                'Set Camera to Allow',
                'Reload the page, then try again'
            ],
            allowLabel: 'I enabled it — Try again',
            cancelLabel: 'Cancel'
        });
        return retry;
    }

    const ok = await showPermissionPopup({
        mode: 'ask',
        title: 'Allow Camera access?',
        body: 'ReeferON needs the camera to capture Store Front and freezer photos (date & time stamp).',
        steps: [
            'Tap Allow on the next browser popup',
            'Prefer the rear camera for clear store photos'
        ],
        allowLabel: 'Allow Camera',
        cancelLabel: 'Not now'
    });
    return ok;
}

async function ensureCameraAndLocationPermissions() {
    // Photos no longer need location — keep helper for any legacy callers
    const camOk = await ensureCameraPermission();
    return { camera: camOk, location: false };
}

/**
 * Normalize to 10-digit Indian mobile (no +91 / 0 prefix).
 * Handles paste/autofill like +91XXXXXXXXXX, 91XXXXXXXXXX, 0XXXXXXXXXX.
 */
function normalizeIndianMobileDigits(value) {
    let digits = String(value || '').replace(/\D/g, '');
    if (digits.length >= 12 && digits.indexOf('91') === 0) {
        digits = digits.slice(-10);
    } else if (digits.length === 11 && digits.charAt(0) === '0') {
        digits = digits.slice(1);
    } else if (digits.length > 10) {
        digits = digits.slice(-10);
    }
    return digits.slice(0, 10);
}

function isValidIndianMobile(value) {
    const digits = normalizeIndianMobileDigits(value);
    if (digits === '') return true; // optional empty
    return /^[6-9]\d{9}$/.test(digits);
}

// +91 prefix fields: exactly 10 digits (6–9 start)
function initIndianPhoneInputs() {
    document.querySelectorAll('#phone_number, #phone').forEach(function (phoneInput) {
        phoneInput.setAttribute('maxlength', '10');
        phoneInput.setAttribute('inputmode', 'numeric');
        phoneInput.setAttribute('autocomplete', 'tel-national');
        // Avoid cryptic browser pattern tooltips — we validate in JS
        phoneInput.removeAttribute('pattern');
        phoneInput.removeAttribute('required');

        // Normalize existing/autofilled value once
        if (phoneInput.value) {
            phoneInput.value = normalizeIndianMobileDigits(phoneInput.value);
        }

        phoneInput.addEventListener('input', function () {
            const caret = this.selectionStart;
            const before = this.value;
            this.value = normalizeIndianMobileDigits(this.value);
            // Keep caret reasonable after strip
            if (typeof caret === 'number' && before.length === this.value.length) {
                try { this.setSelectionRange(caret, caret); } catch (e) { /* ignore */ }
            }
        });

        phoneInput.addEventListener('blur', function () {
            this.value = normalizeIndianMobileDigits(this.value);
        });

        phoneInput.addEventListener('paste', function (e) {
            e.preventDefault();
            const text = (e.clipboardData || window.clipboardData).getData('text') || '';
            this.value = normalizeIndianMobileDigits(text);
            this.dispatchEvent(new Event('input', { bubbles: true }));
        });
    });
}

// Sidebar Mobile Toggle
function initSidebarToggle() {
    const toggleBtn = document.getElementById('menu-toggle');
    const sidebar = document.querySelector('.sidebar');
    const backdrop = document.getElementById('sidebar-backdrop');

    function setOpen(open) {
        if (!sidebar) return;
        sidebar.classList.toggle('open', open);
        if (backdrop) {
            backdrop.classList.toggle('show', open);
            backdrop.setAttribute('aria-hidden', open ? 'false' : 'true');
        }
        document.body.style.overflow = open ? 'hidden' : '';
    }

    if (toggleBtn && sidebar) {
        toggleBtn.addEventListener('click', function () {
            setOpen(!sidebar.classList.contains('open'));
        });
    }
    if (backdrop) {
        backdrop.addEventListener('click', function () {
            setOpen(false);
        });
    }
    // Close drawer after nav tap on mobile
    if (sidebar) {
        sidebar.querySelectorAll('.nav-link').forEach(function (link) {
            link.addEventListener('click', function () {
                if (window.matchMedia('(max-width: 992px)').matches) {
                    setOpen(false);
                }
            });
        });
    }
}

/**
 * Faster menu/section switches: top progress bar + content fade + hover prefetch.
 */
function initNavSectionLazyLoading() {
    var bar = document.getElementById('app-nav-progress');
    if (!bar) {
        bar = document.createElement('div');
        bar.id = 'app-nav-progress';
        bar.className = 'app-nav-progress';
        bar.setAttribute('role', 'progressbar');
        bar.setAttribute('aria-hidden', 'true');
        bar.setAttribute('aria-valuemin', '0');
        bar.setAttribute('aria-valuemax', '100');
        bar.innerHTML = '<div class="app-nav-progress-indeterminate"></div>';
        document.body.appendChild(bar);
    }

    var tip = document.getElementById('app-nav-lazy-tip');
    if (!tip) {
        tip = document.createElement('div');
        tip.id = 'app-nav-lazy-tip';
        tip.className = 'app-nav-lazy-tip';
        tip.setAttribute('aria-live', 'polite');
        tip.setAttribute('aria-hidden', 'true');
        tip.innerHTML = '<div class="sp-lazy-spinner" aria-hidden="true"></div><span></span>';
        document.body.appendChild(tip);
    }

    var safetyTimer = null;
    var progressTimer = null;
    var prefetched = Object.create(null);
    var pendingLink = null;
    var NAV_SEL = 'a.nav-link, .sidebar a[href], .field-bottom-nav a[href], .mapp-menu a[href], a.sp-tab, .topbar a[href], a[data-lazy-nav]';

    function showLazy(label, linkEl) {
        var span = tip.querySelector('span');
        if (span) span.textContent = label || 'Loading…';

        bar.classList.add('is-visible', 'is-running');
        bar.setAttribute('aria-hidden', 'false');
        tip.classList.add('is-visible');
        tip.setAttribute('aria-hidden', 'false');
        document.documentElement.classList.add('is-nav-loading');

        if (pendingLink && pendingLink !== linkEl) {
            pendingLink.classList.remove('is-nav-pending');
        }
        pendingLink = linkEl || null;
        if (pendingLink) pendingLink.classList.add('is-nav-pending');

        // Optimistic active state on sidebar / bottom nav / tabs
        if (linkEl) {
            var group = linkEl.closest('.sidebar-nav, .field-bottom-nav, .sp-tabs, .mapp-menu');
            if (group) {
                group.querySelectorAll('.active, .is-nav-pending').forEach(function (el) {
                    if (el !== linkEl) {
                        el.classList.remove('active');
                        el.classList.remove('is-nav-pending');
                    }
                });
                linkEl.classList.add('active');
            }
        }

        if (safetyTimer) clearTimeout(safetyTimer);
        safetyTimer = setTimeout(hideLazy, 12000);

        // Fake progress pulse so slow pages still feel alive
        if (progressTimer) clearTimeout(progressTimer);
        bar.classList.remove('is-done');
        progressTimer = setTimeout(function () {
            bar.classList.add('is-almost');
        }, 900);
    }

    function hideLazy() {
        bar.classList.remove('is-running', 'is-almost');
        bar.classList.add('is-done');
        tip.classList.remove('is-visible');
        tip.setAttribute('aria-hidden', 'true');
        document.documentElement.classList.remove('is-nav-loading');
        if (pendingLink) {
            pendingLink.classList.remove('is-nav-pending');
            pendingLink = null;
        }
        if (safetyTimer) {
            clearTimeout(safetyTimer);
            safetyTimer = null;
        }
        if (progressTimer) {
            clearTimeout(progressTimer);
            progressTimer = null;
        }
        setTimeout(function () {
            bar.classList.remove('is-visible', 'is-done');
            bar.setAttribute('aria-hidden', 'true');
        }, 220);
    }

    window.addEventListener('pageshow', hideLazy);

    function resolveUrl(href) {
        try {
            return new URL(href, window.location.href);
        } catch (e) {
            return null;
        }
    }

    function samePageTarget(href) {
        var url = resolveUrl(href);
        if (!url || url.origin !== window.location.origin) return false;
        var cur = window.location;
        if (url.pathname === cur.pathname && url.search === cur.search && url.hash) return true;
        if (url.href === cur.href) return true;
        return false;
    }

    function shouldLazyNavigate(a) {
        if (!a || a.tagName !== 'A') return false;
        if (a.hasAttribute('download')) return false;
        if (a.getAttribute('target') === '_blank') return false;
        if (a.classList.contains('no-lazy-nav')) return false;
        var href = a.getAttribute('href');
        if (!href || href === '#' || href.indexOf('javascript:') === 0 || href.indexOf('mailto:') === 0 || href.indexOf('tel:') === 0) {
            return false;
        }
        if (samePageTarget(href)) return false;
        var url = resolveUrl(href);
        if (!url || url.origin !== window.location.origin) return false;
        return true;
    }

    function labelForLink(a) {
        var t = (a.getAttribute('data-lazy-label') || '').trim();
        if (!t) {
            var named = a.querySelector('span');
            t = ((named && named.textContent) || a.textContent || '').replace(/\s+/g, ' ').trim();
        }
        if (!t || t.length > 36) return 'Loading…';
        return 'Opening ' + t + '…';
    }

    function prefetchHref(href) {
        var url = resolveUrl(href);
        if (!url || url.origin !== window.location.origin) return;
        if (url.pathname === window.location.pathname && url.search === window.location.search) return;
        var key = url.pathname + url.search;
        if (prefetched[key]) return;
        prefetched[key] = true;
        // Warm HTML into browser cache (GET). Ignore failures.
        if (window.fetch) {
            fetch(url.href, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Purpose': 'prefetch', 'X-Requested-With': 'DF-Prefetch' },
                priority: 'low'
            }).catch(function () { /* ignore */ });
        } else {
            var link = document.createElement('link');
            link.rel = 'prefetch';
            link.href = url.href;
            link.as = 'document';
            document.head.appendChild(link);
        }
    }

    document.addEventListener('click', function (e) {
        if (e.defaultPrevented) return;
        if (e.button !== 0) return;
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

        var a = e.target && e.target.closest ? e.target.closest(NAV_SEL) : null;
        if (!shouldLazyNavigate(a)) return;
        showLazy(labelForLink(a), a);
    }, true);

    // Prefetch on hover / touch so the next menu feels instant
    function onIntent(e) {
        var a = e.target && e.target.closest ? e.target.closest(NAV_SEL) : null;
        if (!shouldLazyNavigate(a)) return;
        prefetchHref(a.getAttribute('href'));
    }
    document.addEventListener('pointerenter', onIntent, true);
    document.addEventListener('touchstart', onIntent, { capture: true, passive: true });

    window.__showNavLazy = showLazy;
    window.__hideNavLazy = hideLazy;
}

// -------------------------------------------------------------
// Real-Time Freezer ID Generation & Validation
// -------------------------------------------------------------
function initIdGenerator() {
    const typeInput = document.getElementById('freezer_type');
    const brandInput = document.getElementById('company_code');
    const modelInput = document.getElementById('model_number');
    const locInput = document.getElementById('location_code');
    const pinInput = document.getElementById('pincode');
    const dateInput = document.getElementById('installation_date');
    const seqInput = document.getElementById('unit_sequence');

    const previewDisplay = document.getElementById('id-preview-display');
    const statusBadge = document.getElementById('id-status-badge');

    if (!typeInput || !previewDisplay) return;

    let debounceTimer = null;

    function sanitizeModel(m) {
        return (m || 'SFR550DDU').replace(/[^a-zA-Z0-9]/g, '').toUpperCase() || 'GENERIC';
    }

    function extractPinCode(p) {
        const digits = (p || '000000').replace(/\D/g, '');
        return digits.length >= 6 ? digits.slice(0, 6) : digits.padStart(6, '0');
    }

    function formatMmYy(d) {
        if (!d) {
            const now = new Date();
            const mm = String(now.getMonth() + 1).padStart(2, '0');
            const yy = String(now.getFullYear()).slice(-2);
            return mm + yy;
        }
        const dt = new Date(d);
        if (isNaN(dt.getTime())) return '0324';
        const mm = String(dt.getMonth() + 1).padStart(2, '0');
        const yy = String(dt.getFullYear()).slice(-2);
        return mm + yy;
    }

    function codeFromTyped(inputEl, listId, fallback) {
        const raw = String((inputEl && inputEl.value) || '').trim();
        if (!raw) return fallback;
        const upper = raw.toUpperCase();
        // Already a short code (DF, RW, …)
        if (/^[A-Z0-9]{1,6}$/.test(upper) && upper.length <= 6 && !/\s/.test(raw)) {
            // Prefer exact datalist code match if option text equals code
            const list = document.getElementById(listId);
            if (list) {
                for (let i = 0; i < list.options.length; i++) {
                    const opt = list.options[i];
                    const code = String(opt.textContent || '').trim().toUpperCase();
                    if (code === upper) return code;
                }
            }
            if (raw.length <= 4) return upper;
        }
        const list = document.getElementById(listId);
        if (list) {
            for (let i = 0; i < list.options.length; i++) {
                const opt = list.options[i];
                if (String(opt.value || '').toLowerCase() === raw.toLowerCase()) {
                    return String(opt.textContent || fallback).trim().toUpperCase() || fallback;
                }
            }
        }
        return fallback;
    }

    function updatePreview() {
        const type = codeFromTyped(typeInput, 'freezer-type-list', 'DF');
        const brand = codeFromTyped(brandInput, 'company-list', 'RW');
        const model = sanitizeModel(modelInput.value);
        const loc = (locInput.value || 'AMD1').replace(/[^a-zA-Z0-9]/g, '').toUpperCase();
        const pinCode = extractPinCode(pinInput ? pinInput.value : '380058');
        const mmyy = formatMmYy(dateInput ? dateInput.value : '');
        const seqRaw = seqInput && seqInput.value ? seqInput.value.trim().toUpperCase() : '';
        const autoSeq = !seqRaw;
        const seq = seqRaw || 'AUTO';

        // Order: TYPE-BRAND-MODEL-LOC-MMYY-PIN-SEQ
        const candidateId = `${type}-${brand}-${model}-${loc}-${mmyy}-${pinCode}-${seq}`;
        previewDisplay.textContent = candidateId;

        // Update chips if present
        const chipType = document.getElementById('chip-type');
        const chipBrand = document.getElementById('chip-brand');
        const chipModel = document.getElementById('chip-model');
        const chipLoc = document.getElementById('chip-loc');
        const chipPin = document.getElementById('chip-pin');
        const chipMmyy = document.getElementById('chip-mmyy');
        const chipSeq = document.getElementById('chip-seq');

        if (chipType) chipType.textContent = type;
        if (chipBrand) chipBrand.textContent = brand;
        if (chipModel) chipModel.textContent = model;
        if (chipLoc) chipLoc.textContent = loc;
        if (chipPin) chipPin.textContent = pinCode;
        if (chipMmyy) chipMmyy.textContent = mmyy;
        if (chipSeq) chipSeq.textContent = seq;

        // Empty sequence → leave ID blank so PHP auto-generates on save
        const hiddenId = document.getElementById('unique_freezer_id');
        if (hiddenId) {
            hiddenId.value = autoSeq ? '' : candidateId;
        }

        // Debounce server validation / auto-seq suggestion
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => {
            checkIdWithServer(type, brand, model, loc, pinCode, mmyy, seqRaw, autoSeq);
        }, 350);
    }

    function checkIdWithServer(type, brand, model, loc, pinCode, mmyy, seqRaw, autoSeq) {
        if (!statusBadge) return;
        statusBadge.textContent = autoSeq ? 'Next sequence…' : 'Checking...';
        statusBadge.className = 'id-preview-badge';

        const params = new URLSearchParams({
            type: type,
            brand: brand,
            model: model,
            loc: loc,
            pin: pinCode,
            mmyy: mmyy,
            seq: seqRaw || ''
        });

        // If editing, include exclude_id
        const excludeId = document.getElementById('exclude_freezer_id');
        if (excludeId && excludeId.value) {
            params.append('exclude_id', excludeId.value);
        }
        const zoneSelect = document.getElementById('zone');
        if (zoneSelect && zoneSelect.value) {
            params.append('zone', zoneSelect.value);
        }

        fetch('api/generate_id.php?' + params.toString())
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, data: data };
                });
            })
            .then(function (pack) {
                const data = pack.data || {};
                if (!pack.ok || !data.success) {
                    statusBadge.textContent = (data && data.error) ? 'Check form' : 'Ready';
                    statusBadge.style.backgroundColor = 'rgba(245, 158, 11, 0.2)';
                    statusBadge.style.color = '#b45309';
                    return;
                }

                const chipSeq = document.getElementById('chip-seq');
                const hiddenId = document.getElementById('unique_freezer_id');

                if (autoSeq) {
                    previewDisplay.textContent = data.suggested_id;
                    if (chipSeq) chipSeq.textContent = data.suggested_seq || 'AUTO';
                    if (hiddenId) hiddenId.value = ''; // server assigns final unique seq on save
                    statusBadge.textContent = 'Next: ' + (data.suggested_seq || '…');
                    statusBadge.style.backgroundColor = 'rgba(16, 185, 129, 0.2)';
                    statusBadge.style.color = '#34d399';
                    return;
                }

                if (data.is_duplicate) {
                    statusBadge.textContent = 'Duplicate - Next: ' + data.suggested_id;
                    statusBadge.style.backgroundColor = 'rgba(239, 68, 68, 0.2)';
                    statusBadge.style.color = '#f87171';
                } else {
                    statusBadge.textContent = 'Valid & Unique';
                    statusBadge.style.backgroundColor = 'rgba(16, 185, 129, 0.2)';
                    statusBadge.style.color = '#34d399';
                }
            })
            .catch(function () {
                statusBadge.textContent = 'Unavailable';
                statusBadge.style.backgroundColor = 'rgba(239, 68, 68, 0.15)';
                statusBadge.style.color = '#b91c1c';
            });
    }

    // Attach listeners
    [typeInput, brandInput, modelInput, locInput, pinInput, dateInput, seqInput].forEach(el => {
        if (el) {
            el.addEventListener('input', updatePreview);
            el.addEventListener('change', updatePreview);
        }
    });

    // Expose preview update globally
    window.updateFreezerIdPreview = updatePreview;

    // Initial run
    updatePreview();
}

// -------------------------------------------------------------
// Geographical Hierarchy Engine (Zone -> City; state auto/hidden)
// -------------------------------------------------------------
function initCascadingLocationSelector() {
    const zoneSelect = document.getElementById('zone');
    const stateInput = document.getElementById('state'); // may be hidden
    const cityInput = document.getElementById('city');
    const cityList = document.getElementById('city-list');
    const pinInput = document.getElementById('pincode');
    const locInput = document.getElementById('location_code');
    const latField = document.getElementById('latitude');
    const lngField = document.getElementById('longitude');

    // Profile/store forms only — skip Users page <select id="city"> (avoids double dropdown)
    if (!cityInput || cityInput.tagName === 'SELECT') return;
    if (cityInput.closest('#user-form-card, #user-create-form, .users-page')) return;

    // Use embedded geo hierarchy or fallback
    const geo = window.GEO_HIERARCHY || {
        'CENTRAL': {
            'Madhya Pradesh': [
                { city: 'Bhopal', code: 'BPL1', prefix: 'BPL', pin: '462001', lat: 23.2599, lng: 77.4126 },
                { city: 'Indore', code: 'IND1', pin: '452001', lat: 22.7196, lng: 75.8577 },
                { city: 'Gwalior', code: 'GWL1', pin: '474001', lat: 26.2183, lng: 78.1828 },
                { city: 'Jabalpur', code: 'JAB1', pin: '482001', lat: 23.1815, lng: 79.9864 },
                { city: 'Ujjain', code: 'UJJ1', pin: '456001', lat: 23.1765, lng: 75.7885 },
                { city: 'Sagar', code: 'SAG1', pin: '470001', lat: 23.8388, lng: 78.7378 },
                { city: 'Ratlam', code: 'RAT1', pin: '457001', lat: 23.3315, lng: 75.0367 },
                { city: 'Rewa', code: 'REW1', pin: '486001', lat: 24.5362, lng: 81.3037 }
            ],
            'Chhattisgarh': [
                { city: 'Raipur', code: 'RAI1', pin: '492001', lat: 21.2514, lng: 81.6296 },
                { city: 'Bilaspur', code: 'BIL1', pin: '495001', lat: 22.0797, lng: 82.1409 },
                { city: 'Durg-Bhilai', code: 'DUR1', pin: '490006', lat: 21.2167, lng: 81.4333 }
            ]
        },
        'WEST': {
            'Gujarat': [
                { city: 'Ahmedabad', code: 'AMD1', pin: '380058', lat: 23.0338, lng: 72.5570 },
                { city: 'Surat', code: 'SUR1', pin: '395001', lat: 21.1702, lng: 72.8311 },
                { city: 'Vadodara', code: 'BRD1', pin: '390001', lat: 22.3072, lng: 73.1812 },
                { city: 'Rajkot', code: 'RAJ1', pin: '360001', lat: 22.3039, lng: 70.8022 },
                { city: 'Gandhinagar', code: 'GND1', pin: '382010', lat: 23.2156, lng: 72.6369 },
                { city: 'Bhavnagar', code: 'BHV1', pin: '364001', lat: 21.7645, lng: 72.1519 }
            ],
            'Maharashtra': [
                { city: 'Mumbai', code: 'MUM1', pin: '400018', lat: 18.9986, lng: 72.8258 },
                { city: 'Pune', code: 'PUN1', pin: '411001', lat: 18.5204, lng: 73.8567 },
                { city: 'Nagpur', code: 'NAG1', pin: '440001', lat: 21.1458, lng: 79.0882 },
                { city: 'Thane', code: 'THA1', pin: '400601', lat: 19.2183, lng: 72.9781 },
                { city: 'Nashik', code: 'NAS1', pin: '422001', lat: 19.9975, lng: 73.7898 },
                { city: 'Aurangabad', code: 'AUR1', pin: '431001', lat: 19.8762, lng: 75.3433 }
            ],
            'Goa': [
                { city: 'Panaji', code: 'GOA1', pin: '403001', lat: 15.4909, lng: 73.8278 },
                { city: 'Margao', code: 'GOA2', pin: '403601', lat: 15.2832, lng: 73.9862 }
            ]
        },
        'NORTH': {
            'Delhi NCR': [
                { city: 'New Delhi', code: 'DEL1', pin: '110001', lat: 28.6139, lng: 77.2090 },
                { city: 'South Delhi', code: 'DEL2', pin: '110017', lat: 28.5355, lng: 77.2100 },
                { city: 'Noida', code: 'NOI1', pin: '201301', lat: 28.5355, lng: 77.3910 },
                { city: 'Gurugram', code: 'GGN1', pin: '122001', lat: 28.4595, lng: 77.0266 }
            ],
            'Rajasthan': [
                { city: 'Jaipur', code: 'JAI1', pin: '302001', lat: 26.9124, lng: 75.7873 },
                { city: 'Jodhpur', code: 'JOD1', pin: '342001', lat: 26.2389, lng: 73.0243 },
                { city: 'Udaipur', code: 'UDA1', pin: '313001', lat: 24.5854, lng: 73.7125 },
                { city: 'Kota', code: 'KOT1', pin: '324001', lat: 25.2138, lng: 75.8648 }
            ],
            'Uttar Pradesh': [
                { city: 'Lucknow', code: 'LKO1', pin: '226001', lat: 26.8467, lng: 80.9462 },
                { city: 'Kanpur', code: 'KNP1', pin: '208001', lat: 26.4499, lng: 80.3319 },
                { city: 'Varanasi', code: 'VAR1', pin: '221001', lat: 25.3176, lng: 82.9739 },
                { city: 'Agra', code: 'AGR1', pin: '282001', lat: 27.1767, lng: 78.0081 }
            ],
            'Punjab': [
                { city: 'Chandigarh', code: 'CHD1', pin: '160001', lat: 30.7333, lng: 76.7794 },
                { city: 'Ludhiana', code: 'LDH1', pin: '141001', lat: 30.9010, lng: 75.8573 },
                { city: 'Amritsar', code: 'ASR1', pin: '143001', lat: 31.6340, lng: 74.8723 }
            ]
        },
        'SOUTH': {
            'Karnataka': [
                { city: 'Bengaluru', code: 'BLR1', pin: '560001', lat: 12.9716, lng: 77.5946 },
                { city: 'Mysuru', code: 'MYS1', pin: '570001', lat: 12.2958, lng: 76.6394 },
                { city: 'Hubballi', code: 'HUB1', pin: '580020', lat: 15.3647, lng: 75.1240 }
            ],
            'Telangana': [
                { city: 'Hyderabad', code: 'HYD1', pin: '500001', lat: 17.3850, lng: 78.4867 },
                { city: 'Warangal', code: 'WAR1', pin: '506002', lat: 17.9689, lng: 79.5941 }
            ],
            'Tamil Nadu': [
                { city: 'Chennai', code: 'CHN1', pin: '600001', lat: 13.0827, lng: 80.2707 },
                { city: 'Coimbatore', code: 'CBE1', pin: '641001', lat: 11.0168, lng: 76.9558 }
            ],
            'Kerala': [
                { city: 'Kochi', code: 'COK1', pin: '682001', lat: 9.9312, lng: 76.2673 },
                { city: 'Thiruvananthapuram', code: 'TRV1', pin: '695001', lat: 8.5241, lng: 76.9366 }
            ]
        },
        'EAST': {
            'West Bengal': [
                { city: 'Kolkata', code: 'KOL1', pin: '700001', lat: 22.5726, lng: 88.3639 },
                { city: 'Howrah', code: 'HOW1', pin: '711101', lat: 22.5958, lng: 88.2636 }
            ],
            'Bihar': [
                { city: 'Patna', code: 'PAT1', pin: '800001', lat: 25.5941, lng: 85.1376 }
            ],
            'Odisha': [
                { city: 'Bhubaneswar', code: 'BBI1', pin: '751001', lat: 20.2961, lng: 85.8245 }
            ],
            'Assam': [
                { city: 'Guwahati', code: 'GAU1', pin: '781001', lat: 26.1445, lng: 91.7362 }
            ]
        }
    };

    function getStates(zoneFilter) {
        let states = [];
        for (const [z, zoneStates] of Object.entries(geo)) {
            if (!zoneFilter || zoneFilter === z) {
                states = states.concat(Object.keys(zoneStates));
            }
        }
        return [...new Set(states)].sort();
    }

    function getCitiesForState(stateName) {
        if (!stateName) return [];
        const norm = stateName.toLowerCase().trim();
        for (const [z, zoneStates] of Object.entries(geo)) {
            for (const [st, cities] of Object.entries(zoneStates)) {
                if (st.toLowerCase() === norm) {
                    return cities;
                }
            }
        }
        return [];
    }

    function findZoneForState(stateName) {
        if (!stateName) return null;
        const norm = stateName.toLowerCase().trim();
        for (const [z, zoneStates] of Object.entries(geo)) {
            for (const st of Object.keys(zoneStates)) {
                if (st.toLowerCase() === norm) {
                    return z;
                }
            }
        }
        return null;
    }

    function getCitiesForZone(zoneFilter) {
        let cities = [];
        for (const [z, zoneStates] of Object.entries(geo)) {
            if (zoneFilter && zoneFilter !== z) continue;
            for (const [st, cityArr] of Object.entries(zoneStates)) {
                cityArr.forEach(c => cities.push({ ...c, state: st, zone: z }));
            }
        }
        cities.sort((a, b) => a.city.localeCompare(b.city));
        return cities;
    }

    function findCityMatch(cityName, preferredZone) {
        const needle = cityName.toLowerCase().trim();
        if (!needle) return null;
        const zoneCities = preferredZone ? getCitiesForZone(preferredZone) : [];
        let match = zoneCities.find(c => c.city.toLowerCase() === needle);
        if (match) return match;
        return getCitiesForZone('').find(c => c.city.toLowerCase() === needle) || null;
    }

    function populateCitySuggestions(zoneFilter) {
        const zone = zoneFilter || (zoneSelect ? zoneSelect.value : '');
        const cities = getCitiesForZone(zone);

        // Keep datalist in sync (desktop fallback)
        if (cityList) {
            cityList.innerHTML = '';
            cities.forEach(c => {
                const prefix = resolveCityPrefix(c.city, c);
                const opt = document.createElement('option');
                opt.value = c.city;
                opt.label = `${c.city} (${prefix}1/2/3) · ${c.state} · PIN ${c.pin}`;
                cityList.appendChild(opt);
            });
        }

        // Custom dropdown pool for type-to-filter UX
        cityInput.dataset.zoneCities = JSON.stringify(cities.map(c => ({
            city: c.city,
            state: c.state,
            pin: c.pin,
            zone: c.zone,
            code: c.code || ''
        })));

        if (zone) {
            cityInput.placeholder = 'Type city in ' + zone + ' zone…';
            cityInput.title = cities.length + ' cities in ' + zone;
        } else {
            cityInput.placeholder = 'Select zone first, then type city';
            cityInput.title = 'Select a zone to see its cities';
        }

        // Only show dropdown while city field is focused
        if (document.activeElement === cityInput) {
            renderCityAutocomplete(cityInput.value || '');
        }
    }

    function ensureCityAutocomplete() {
        const group = cityInput.closest('tr, .form-group') || cityInput.parentElement;
        if (!group) return null;
        group.classList.add('city-autocomplete-wrap');
        if (getComputedStyle(group).position === 'static') {
            group.style.position = 'relative';
        }
        let panel = group.querySelector('.city-autocomplete');
        if (!panel) {
            panel = document.createElement('div');
            panel.className = 'city-autocomplete';
            panel.setAttribute('role', 'listbox');
            panel.hidden = true;
            group.appendChild(panel);
        }
        return panel;
    }

    function hideCityAutocomplete() {
        const panel = ensureCityAutocomplete();
        if (panel) panel.hidden = true;
    }

    function renderCityAutocomplete(query) {
        const panel = ensureCityAutocomplete();
        if (!panel) return;

        const zone = zoneSelect ? zoneSelect.value : '';
        if (!zone) {
            panel.innerHTML = '<div class="city-autocomplete-empty">Select <strong>Zone</strong> first to see cities</div>';
            panel.hidden = false;
            return;
        }

        let cities = [];
        try {
            cities = JSON.parse(cityInput.dataset.zoneCities || '[]');
        } catch (e) {
            cities = getCitiesForZone(zone);
        }

        const q = String(query || '').trim().toLowerCase();
        const filtered = q
            ? cities.filter(c =>
                c.city.toLowerCase().includes(q)
                || String(c.state || '').toLowerCase().includes(q)
                || String(c.pin || '').includes(q)
            )
            : cities;

        if (!filtered.length) {
            panel.innerHTML = '<div class="city-autocomplete-empty">No city in ' + zone + ' matching “' + (query || '') + '”. You can still type a custom city.</div>';
            panel.hidden = false;
            return;
        }

        panel.innerHTML = filtered.slice(0, 40).map(c => {
            const prefix = resolveCityPrefix(c.city, c);
            return `<button type="button" class="city-autocomplete-item" role="option" data-city="${escapeHtmlAttr(c.city)}" data-state="${escapeHtmlAttr(c.state || '')}">
                <span class="city-ac-name">${escapeHtml(c.city)}</span>
                <span class="city-ac-meta">${escapeHtml(c.state || '')} · ${escapeHtml(prefix)} · PIN ${escapeHtml(c.pin || '')}</span>
            </button>`;
        }).join('');
        panel.hidden = false;

        panel.querySelectorAll('.city-autocomplete-item').forEach(btn => {
            const pick = function (e) {
                e.preventDefault();
                e.stopPropagation();
                cityInput.value = this.getAttribute('data-city') || '';
                if (stateInput) stateInput.value = this.getAttribute('data-state') || '';
                hideCityAutocomplete();
                onCityChanged();
                cityInput.dispatchEvent(new Event('change', { bubbles: true }));
            };
            // pointerdown works on mobile + desktop (mousedown alone can lose to blur)
            btn.addEventListener('pointerdown', pick);
            btn.addEventListener('mousedown', pick);
        });
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function escapeHtmlAttr(str) {
        return escapeHtml(str).replace(/'/g, '&#39;');
    }

    // Zone-filtered city typeahead (custom dropdown — clearer than native datalist)
    cityInput.setAttribute('autocomplete', 'off');
    cityInput.removeAttribute('list'); // avoid fighting browser datalist UI
    cityInput.addEventListener('focus', function () {
        populateCitySuggestions(zoneSelect ? zoneSelect.value : '');
        renderCityAutocomplete(cityInput.value);
    });
    cityInput.addEventListener('input', function () {
        renderCityAutocomplete(cityInput.value);
    });
    cityInput.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') hideCityAutocomplete();
    });
    cityInput.addEventListener('blur', function () {
        // Longer delay so mobile tap on option registers before hide
        setTimeout(hideCityAutocomplete, 280);
    });

    window.refreshZoneCitySuggestions = function (zone) {
        populateCitySuggestions(zone || (zoneSelect ? zoneSelect.value : ''));
    };

    /** City → AMD / BPL / MUM / PUN… then codes AMD1, AMD2, AMD3 */
    function resolveCityPrefix(cityName, match) {
        const map = window.CITY_LOC_PREFIXES || {};
        const needle = String(cityName || '').trim();
        if (needle && map[needle]) return String(map[needle]).toUpperCase();
        // Case-insensitive lookup
        const key = Object.keys(map).find(k => k.toLowerCase() === needle.toLowerCase());
        if (key) return String(map[key]).toUpperCase();
        if (match && match.prefix) return String(match.prefix).toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3);
        if (match && match.code) return String(match.code).toUpperCase().replace(/\d+$/, '').replace(/[^A-Z]/g, '').slice(0, 3);
        const fallback = needle.replace(/[^A-Za-z]/g, '').toUpperCase().slice(0, 3);
        return fallback || 'LOC';
    }

    function locationCodesForPrefix(prefix) {
        const p = String(prefix || 'LOC').toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3) || 'LOC';
        return [1, 2, 3].map(n => p + n);
    }

    function populateLocationCodes(prefix, preferredCode) {
        if (!locInput) return;
        const codes = locationCodesForPrefix(prefix);
        const keep = preferredCode ? String(preferredCode).toUpperCase() : '';
        const prev = String(locInput.value || '').toUpperCase();

        // Display-only: auto from city — no mouse/select interaction
        locInput.readOnly = true;
        locInput.tabIndex = -1;
        locInput.classList.add('form-control-display');
        locInput.removeAttribute('list');
        locInput.style.pointerEvents = 'none';
        locInput.style.cursor = 'default';

        if (keep && /^[A-Z]{2,4}\d+$/.test(keep)) {
            locInput.value = keep;
        } else if (prev && codes.includes(prev)) {
            locInput.value = prev;
        } else {
            locInput.value = codes[0] || '';
        }

        locInput.dispatchEvent(new Event('change', { bubbles: true }));
        locInput.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // 1. Zone → only that zone's cities in typeahead
    if (zoneSelect) {
        zoneSelect.addEventListener('change', function () {
            const chosenZone = this.value;
            populateCitySuggestions(chosenZone);
            if (cityInput.value) {
                const match = findCityMatch(cityInput.value, chosenZone);
                if (!match || match.zone !== chosenZone) {
                    // Keep GPS/geocode city — do not wipe after reverse geocode
                    const fromGps = window.__locationSource === 'geocode' || window.__locationSource === 'gps';
                    if (!fromGps) {
                        cityInput.value = '';
                        if (stateInput) stateInput.value = '';
                        if (document.activeElement === cityInput) {
                            renderCityAutocomplete('');
                        }
                    } else if (typeof onCityChanged === 'function') {
                        onCityChanged();
                    }
                } else {
                    onCityChanged();
                }
            } else if (document.activeElement === cityInput) {
                renderCityAutocomplete('');
            }
            if (typeof window.updateFreezerIdPreview === 'function') {
                window.updateFreezerIdPreview();
            }
        });
    }

    // 2. City → auto state (hidden) + PIN + location codes (PREFIX1/2/3) + map
    function onCityChanged() {
        const cityName = cityInput.value.trim();
        if (!cityName) return;

        const preferredZone = zoneSelect ? zoneSelect.value : '';
        const match = findCityMatch(cityName, preferredZone);
        const prefix = resolveCityPrefix(cityName, match);

        if (match) {
            if (stateInput) stateInput.value = match.state;
            if (zoneSelect && match.zone && zoneSelect.value !== match.zone) {
                zoneSelect.value = match.zone;
                populateCitySuggestions(match.zone);
            }

            populateLocationCodes(prefix, match.code || (prefix + '1'));

            // Never overwrite GPS/photo location (PIN, lat/lng, map) with city-center defaults
            const locFromGps = window.__locationSource === 'geocode'
                || window.__locationSource === 'gps'
                || window.__pincodeSource === 'geocode'
                || window.__pincodeSource === 'gps';

            if (pinInput && !locFromGps && !String(pinInput.value || '').trim()) {
                pinInput.value = match.pin;
                window.__pincodeSource = 'city';
                pinInput.dispatchEvent(new Event('input', { bubbles: true }));
            }

            // Keep live Store Front GPS — do not jump map/coords to city center
            if (match.lat && match.lng && !locFromGps) {
                if (latField) latField.value = match.lat.toFixed(6);
                if (lngField) lngField.value = match.lng.toFixed(6);

                const dispLat = document.getElementById('disp-lat');
                const dispLng = document.getElementById('disp-lng');
                const dispAcc = document.getElementById('disp-acc');
                if (dispLat) dispLat.textContent = match.lat.toFixed(6);
                if (dispLng) dispLng.textContent = match.lng.toFixed(6);
                if (dispAcc) dispAcc.textContent = '± City Center Reference';

                if (window.leafletMap && window.leafletMarker) {
                    const newLatLng = new L.LatLng(match.lat, match.lng);
                    window.leafletMarker.setLatLng(newLatLng);
                    window.leafletMap.panTo(newLatLng);
                }
            }

            if (typeof window.updateFreezerIdPreview === 'function') {
                window.updateFreezerIdPreview();
            }
        } else if (cityName.length >= 3) {
            populateLocationCodes(prefix, prefix + '1');
            if (typeof window.updateFreezerIdPreview === 'function') {
                window.updateFreezerIdPreview();
            }
        }
    }

    cityInput.addEventListener('input', onCityChanged);
    cityInput.addEventListener('change', onCityChanged);

    // Initial city suggestions by zone + sync location codes if city already filled
    populateCitySuggestions(zoneSelect ? zoneSelect.value : '');
    if (cityInput.value.trim()) {
        onCityChanged();
    }
}

// -------------------------------------------------------------
// Mobile GPS Geolocation Capture
// -------------------------------------------------------------
function initGpsCapture() {
    const statusPill = document.getElementById('gps-status-pill');

    async function resolvePlace(lat, lng, accuracyMeters) {
        applyGpsToForm(lat, lng, accuracyMeters, 'Finding place name…');
        try {
            const data = await reverseGeocodeAndFill(lat, lng);
            const place = formatPlaceLabel(data);
            applyGpsToForm(lat, lng, accuracyMeters, place || data.display_name || 'Location captured');
            if (statusPill) {
                statusPill.innerHTML = '✓ Place detected';
                statusPill.style.color = '#15803d';
                statusPill.style.backgroundColor = '#dcfce7';
            }
        } catch (e) {
            console.warn(e);
            applyGpsToForm(lat, lng, accuracyMeters, 'GPS OK — address lookup failed. Fill address manually.');
            if (statusPill) {
                statusPill.innerHTML = '✓ GPS (±' + Number(accuracyMeters).toFixed(0) + 'm)';
                statusPill.style.color = '#15803d';
                statusPill.style.backgroundColor = '#dcfce7';
            }
        }
    }

    // Used by Store Front photo / Save current location (no separate Capture GPS button)
    window.resolveGpsPlace = resolvePlace;
}

/**
 * Paste Google Maps share link → fill hidden lat/lng (no manual lat/lng typing).
 */
function parseMapsLinkClient(text) {
    const raw = String(text || '').trim();
    if (!raw) return null;
    const patterns = [
        /@(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/,
        /!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/,
        /[?&](?:q|query)=(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/i,
        /[?&]ll=(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/i,
        /[?&]destination=(-?\d{1,2}\.\d+)\s*,\s*(-?\d{1,3}\.\d+)/i,
        /(?:^|[^\d.-])(-?\d{1,2}\.\d{3,})\s*[, ]\s*(-?\d{1,3}\.\d{3,})(?:[^\d.]|$)/
    ];
    for (let i = 0; i < patterns.length; i++) {
        const m = raw.match(patterns[i]);
        if (!m) continue;
        const lat = parseFloat(m[1]);
        const lng = parseFloat(m[2]);
        if (!Number.isFinite(lat) || !Number.isFinite(lng)) continue;
        if (lat < -90 || lat > 90 || lng < -180 || lng > 180) continue;
        if (Math.abs(lat) < 0.00001 && Math.abs(lng) < 0.00001) continue;
        return { lat: lat, lng: lng };
    }
    return null;
}

function isShortMapsLink(text) {
    return /maps\.app\.goo\.gl|goo\.gl\/maps|g\.co\//i.test(String(text || ''));
}

async function applyMapsPasteText(text, btn) {
    const statusPill = document.getElementById('gps-status-pill');
    const input = document.getElementById('maps_paste_input');
    const value = String(text || (input && input.value) || '').trim();
    if (!value) {
        window.alert('Paste a Google Maps link first.');
        if (input) input.focus();
        return false;
    }

    let coords = parseMapsLinkClient(value);
    let mapsUrl = value;

    if (!coords || isShortMapsLink(value)) {
        if (btn) {
            btn.disabled = true;
            btn.dataset.prevLabel = btn.textContent;
            btn.textContent = 'Reading link…';
        }
        try {
            const csrf = getCsrfToken();
            const res = await fetch('api/resolve_maps_link.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify({ text: value, csrf_token: csrf })
            });
            const data = await res.json().catch(function () { return null; });
            if (!data || !data.ok) {
                throw new Error((data && data.error) || 'Could not read Maps link');
            }
            coords = { lat: Number(data.latitude), lng: Number(data.longitude) };
            if (data.location_link) mapsUrl = data.location_link;
        } catch (err) {
            window.alert(err.message || 'Could not read Maps link. Open Maps → Share → Copy link, then paste again.');
            return false;
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = btn.dataset.prevLabel || 'Apply link';
            }
        }
    }

    if (!coords) {
        window.alert('Could not read location from that text. Paste a full Google Maps share link.');
        return false;
    }

    const linkInput = document.getElementById('location_link');
    if (linkInput) linkInput.value = mapsUrl.indexOf('http') === 0
        ? mapsUrl
        : mapsLinkForCoords(coords.lat, coords.lng);

    if (typeof window.resolveGpsPlace === 'function') {
        await window.resolveGpsPlace(coords.lat, coords.lng, null);
    } else {
        applyGpsToForm(coords.lat, coords.lng, null, 'Maps link applied');
    }

    if (statusPill) {
        statusPill.innerHTML = '✓ Maps link applied';
        statusPill.style.color = '#15803d';
        statusPill.style.backgroundColor = '#dcfce7';
    }
    if (typeof showAppToast === 'function') {
        showAppToast('Location applied from Google Maps link', { duration: 3500 });
    }
    return true;
}

function initMapsLinkPaste() {
    const applyBtn = document.querySelector('[data-apply-maps-link], #maps_paste_apply');
    const input = document.getElementById('maps_paste_input');
    if (!applyBtn && !input) return;

    if (applyBtn && applyBtn.dataset.mapsBound !== '1') {
        applyBtn.dataset.mapsBound = '1';
        applyBtn.addEventListener('click', function (e) {
            e.preventDefault();
            applyMapsPasteText(input ? input.value : '', applyBtn);
        });
    }
    if (input && input.dataset.mapsBound !== '1') {
        input.dataset.mapsBound = '1';
        input.addEventListener('paste', function () {
            setTimeout(function () {
                // Auto-apply after paste when link looks usable
                const v = (input.value || '').trim();
                if (v.length > 12 && (v.indexOf('http') === 0 || parseMapsLinkClient(v))) {
                    applyMapsPasteText(v, applyBtn);
                }
            }, 50);
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                applyMapsPasteText(input.value, applyBtn);
            }
        });
    }
}

window.applyMapsPasteText = applyMapsPasteText;
window.parseMapsLinkClient = parseMapsLinkClient;

// -------------------------------------------------------------
// Camera-only capture (no gallery) + Previews / Retake / Remove
// -------------------------------------------------------------
let activeCameraStream = null;

function stopActiveCameraStream() {
    if (activeCameraStream) {
        activeCameraStream.getTracks().forEach(t => t.stop());
        activeCameraStream = null;
    }
}

function assignFileToInput(input, file) {
    try {
        const dt = new DataTransfer();
        dt.items.add(file);
        input.files = dt.files;
        input.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
    } catch (err) {
        console.warn('Could not assign captured file', err);
        return false;
    }
}

// -------------------------------------------------------------
// GPS Map Camera stamp (overlay on captured photos)
// -------------------------------------------------------------
async function reverseGeocodeOnly(lat, lng) {
    const url = `https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&addressdetails=1&zoom=18`;
    const res = await fetch(url, { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error('Geocode failed');
    return res.json();
}

function formatGpsStampHeader(address) {
    const a = address || {};
    const city = a.city || a.town || a.village || a.municipality || a.county || '';
    const state = a.state || '';
    const country = a.country || 'India';
    return [city, state, country].filter(Boolean).join(', ') || 'Location';
}

/** Short street line for stamp — full Nominatim display_name is too long for panel. */
function formatGpsStampAddress(data) {
    if (!data) return '';
    const a = data.address || {};
    const parts = [
        a.house_number,
        a.road || a.pedestrian || a.footway || a.path,
        a.neighbourhood || a.suburb || a.quarter || a.residential,
        a.city || a.town || a.village || a.municipality,
        a.postcode
    ].filter(Boolean);
    if (parts.length) return parts.join(', ');
    if (data.display_name) {
        return String(data.display_name).split(',').slice(0, 4).join(',').trim();
    }
    return formatPlaceLabel(data);
}

function formatGpsStampTimestamp(date) {
    const d = date || new Date();
    const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const day = days[d.getDay()];
    const dd = String(d.getDate()).padStart(2, '0');
    const mm = String(d.getMonth() + 1).padStart(2, '0');
    const yyyy = d.getFullYear();
    let h = d.getHours();
    const min = String(d.getMinutes()).padStart(2, '0');
    const sec = String(d.getSeconds()).padStart(2, '0');
    const ampm = h >= 12 ? 'pm' : 'am';
    h = h % 12;
    if (h === 0) h = 12;
    const hh = String(h).padStart(2, '0');
    const offsetMin = -d.getTimezoneOffset();
    const sign = offsetMin >= 0 ? '+' : '-';
    const abs = Math.abs(offsetMin);
    const oh = String(Math.floor(abs / 60)).padStart(2, '0');
    const om = String(abs % 60).padStart(2, '0');
    // Compact so it fits inside the stamp panel on phone photos
    return `${day} ${dd}/${mm}/${yyyy}  ${hh}:${min}:${sec} ${ampm}  GMT${sign}${oh}:${om}`;
}

function canvasFitText(ctx, text, maxWidth) {
    let t = String(text || '');
    if (!t) return '';
    if (ctx.measureText(t).width <= maxWidth) return t;
    while (t.length > 4 && ctx.measureText(t + '…').width > maxWidth) {
        t = t.slice(0, -1);
    }
    return t + '…';
}

function canvasWrapText(ctx, text, x, y, maxWidth, lineHeight, maxLines) {
    const words = String(text || '').split(/\s+/).filter(Boolean);
    const lines = [];
    let line = '';
    for (let i = 0; i < words.length; i++) {
        const test = line ? (line + ' ' + words[i]) : words[i];
        if (ctx.measureText(test).width > maxWidth && line) {
            lines.push(line);
            line = words[i];
            if (lines.length >= maxLines) {
                line = '';
                break;
            }
        } else {
            line = test;
        }
    }
    if (line && lines.length < maxLines) lines.push(line);
    if (lines.length === maxLines && lines.length) {
        lines[maxLines - 1] = canvasFitText(ctx, lines[maxLines - 1], maxWidth);
    }
    lines.forEach((ln, i) => ctx.fillText(ln, x, y + i * lineHeight));
    return lines.length || 1;
}

function loadImageFromUrl(url) {
    return new Promise((resolve, reject) => {
        const img = new Image();
        img.crossOrigin = 'anonymous';
        img.onload = () => resolve(img);
        img.onerror = () => reject(new Error('Map thumb failed'));
        img.src = url;
    });
}

async function loadImageFromBlob(blob) {
    // Honor EXIF orientation so stamp sits correctly on phone photos
    if (typeof createImageBitmap === 'function') {
        try {
            return await createImageBitmap(blob, { imageOrientation: 'from-image' });
        } catch (e) {
            try {
                return await createImageBitmap(blob);
            } catch (e2) { /* fall through */ }
        }
    }
    return new Promise((resolve, reject) => {
        const url = URL.createObjectURL(blob);
        const img = new Image();
        img.onload = () => {
            URL.revokeObjectURL(url);
            resolve(img);
        };
        img.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('Image load failed'));
        };
        img.src = url;
    });
}

/**
 * Stamps GPS Map Camera overlay (map + place + lat/lng + time) onto a photo blob.
 * Font sizes are capped for high-res phone cameras so text stays inside the panel.
 */
async function stampGpsOverlayOnBlob(blob, lat, lng) {
    if (!blob || typeof lat !== 'number' || typeof lng !== 'number') {
        return blob;
    }

    let geo = null;
    try {
        geo = await reverseGeocodeOnly(lat, lng);
    } catch (e) {
        console.warn('GPS stamp geocode failed', e);
    }

    const headerRaw = formatGpsStampHeader(geo && geo.address) + ' 🇮🇳';
    const address = formatGpsStampAddress(geo) || 'Address unavailable';
    const coords = `Lat ${Number(lat).toFixed(6)}°   Long ${Number(lng).toFixed(6)}°`;
    const when = formatGpsStampTimestamp(new Date());

    let mapImg = null;
    try {
        mapImg = await loadImageFromUrl(
            'api/map_thumb.php?lat=' + encodeURIComponent(lat) + '&lng=' + encodeURIComponent(lng) + '&t=' + Date.now()
        );
    } catch (e) {
        console.warn('GPS stamp map thumb failed', e);
    }

    const photo = await loadImageFromBlob(blob);
    const w = photo.width || photo.naturalWidth;
    const h = photo.height || photo.naturalHeight;
    if (!w || !h) return blob;

    const canvas = document.createElement('canvas');
    canvas.width = w;
    canvas.height = h;
    const ctx = canvas.getContext('2d');
    ctx.drawImage(photo, 0, 0, w, h);

    // Larger stamp for readability — still capped so 12MP phones don't explode fonts
    const ref = Math.min(w, h);
    const s = Math.max(0.75, Math.min(1.75, ref / 900));
    const pad = Math.round(18 * s);
    const titleSize = Math.round(30 * s);
    const bodySize = Math.round(22 * s);
    const noteSize = Math.round(16 * s);
    const lineGap = Math.round(7 * s);
    const radius = Math.round(14 * s);

    const panelW = w - pad * 2;
    const mapSize = Math.round(Math.min(panelW * 0.32, 240 * s));
    const textGap = Math.round(16 * s);
    const textX = pad + Math.round(pad * 0.55) + mapSize + textGap;
    const textMaxW = Math.max(100, panelW - (textX - pad) - pad);

    // Measure content height so location + datetime always fit inside panel
    ctx.font = `700 ${titleSize}px system-ui, -apple-system, Segoe UI, sans-serif`;
    const headerLines = 1;
    ctx.font = `500 ${bodySize}px system-ui, -apple-system, Segoe UI, sans-serif`;
    // rough wrap count for address (2 lines max)
    const addrProbe = String(address).split(/\s+/);
    let probeLine = '';
    let addrLineCount = 1;
    for (let i = 0; i < addrProbe.length; i++) {
        const t = probeLine ? probeLine + ' ' + addrProbe[i] : addrProbe[i];
        if (ctx.measureText(t).width > textMaxW && probeLine) {
            addrLineCount++;
            probeLine = addrProbe[i];
            if (addrLineCount >= 2) break;
        } else {
            probeLine = t;
        }
    }
    addrLineCount = Math.min(2, Math.max(1, addrLineCount));

    const contentH =
        pad +
        headerLines * titleSize + lineGap +
        addrLineCount * (bodySize + 3) + lineGap +
        bodySize + lineGap + // coords
        bodySize + lineGap + // datetime
        noteSize +
        pad;

    const panelH = Math.max(
        mapSize + pad * 1.6,
        contentH,
        Math.round(160 * s)
    );
    const maxPanelH = Math.round(h * 0.42);
    const finalPanelH = Math.min(panelH, maxPanelH);
    const panelX = pad;
    const panelY = h - finalPanelH - pad;

    // Panel background
    ctx.save();
    ctx.fillStyle = 'rgba(0, 0, 0, 0.78)';
    roundRectPath(ctx, panelX, panelY, panelW, finalPanelH, radius);
    ctx.fill();

    // Clip all stamp content to panel so nothing spills
    roundRectPath(ctx, panelX, panelY, panelW, finalPanelH, radius);
    ctx.clip();

    // Map thumb
    const mapX = panelX + Math.round(pad * 0.55);
    const mapY = panelY + Math.round((finalPanelH - mapSize) / 2);
    const mapR = Math.max(6, Math.round(radius * 0.65));
    ctx.save();
    roundRectPath(ctx, mapX, mapY, mapSize, mapSize, mapR);
    ctx.clip();
    if (mapImg) {
        ctx.drawImage(mapImg, mapX, mapY, mapSize, mapSize);
    } else {
        ctx.fillStyle = '#1e293b';
        ctx.fillRect(mapX, mapY, mapSize, mapSize);
        ctx.fillStyle = '#ef4444';
        ctx.beginPath();
        ctx.arc(mapX + mapSize / 2, mapY + mapSize / 2, mapSize * 0.08, 0, Math.PI * 2);
        ctx.fill();
    }
    ctx.restore();

    // Text — reserved bottom rows for coords + datetime so they never get pushed out
    ctx.textBaseline = 'top';
    const textBottomReserve = bodySize + lineGap + bodySize + lineGap + noteSize + pad * 0.4;
    let ty = panelY + Math.round(pad * 0.7);
    const textBottomLimit = panelY + finalPanelH - textBottomReserve;

    // Brand (top-right, above content)
    ctx.font = `600 ${noteSize}px system-ui, -apple-system, Segoe UI, sans-serif`;
    const brand = 'GPS Map Camera';
    const brandW = ctx.measureText(brand).width;
    ctx.fillStyle = 'rgba(255,255,255,0.8)';
    ctx.fillText(brand, panelX + panelW - pad - brandW, panelY + Math.round(pad * 0.45));

    // City / state header (leave room for brand)
    ctx.fillStyle = '#ffffff';
    ctx.font = `700 ${titleSize}px system-ui, -apple-system, Segoe UI, sans-serif`;
    const headerMaxW = Math.max(60, textMaxW - brandW - Math.round(8 * s));
    ctx.fillText(canvasFitText(ctx, headerRaw, headerMaxW), textX, ty);
    ty += titleSize + lineGap;

    // Address (max 2 lines, clipped before datetime zone)
    if (ty < textBottomLimit) {
        ctx.fillStyle = 'rgba(255,255,255,0.92)';
        ctx.font = `500 ${bodySize}px system-ui, -apple-system, Segoe UI, sans-serif`;
        const maxAddrLines = Math.max(1, Math.min(2, Math.floor((textBottomLimit - ty) / (bodySize + 3))));
        const used = canvasWrapText(ctx, address, textX, ty, textMaxW, bodySize + 3, maxAddrLines);
        ty += used * (bodySize + 3) + lineGap;
    }

    // Lat / Long — always inside panel
    const coordsY = Math.min(Math.max(ty, panelY + pad), panelY + finalPanelH - (bodySize + lineGap + bodySize + noteSize + pad * 0.5));
    ctx.fillStyle = '#ffffff';
    ctx.font = `600 ${bodySize}px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace`;
    ctx.fillText(canvasFitText(ctx, coords, textMaxW), textX, coordsY);

    // Date / time — always inside panel
    const whenY = coordsY + bodySize + lineGap;
    ctx.fillStyle = 'rgba(255,255,255,0.95)';
    ctx.font = `600 ${bodySize}px system-ui, -apple-system, Segoe UI, sans-serif`;
    ctx.fillText(canvasFitText(ctx, when, textMaxW), textX, whenY);

    // Note footer
    const noteY = Math.min(whenY + bodySize + lineGap, panelY + finalPanelH - noteSize - Math.round(pad * 0.35));
    ctx.fillStyle = 'rgba(255,255,255,0.7)';
    ctx.font = `500 ${noteSize}px system-ui, -apple-system, Segoe UI, sans-serif`;
    ctx.fillText(canvasFitText(ctx, 'Note : Captured by GPS Map Camera', textMaxW), textX, noteY);

    ctx.restore();

    if (typeof photo.close === 'function') {
        try { photo.close(); } catch (e) { /* ImageBitmap */ }
    }

    return await new Promise((resolve) => {
        canvas.toBlob(function (outBlob) {
            resolve(outBlob || blob);
        }, 'image/jpeg', 0.92);
    });
}

function roundRectPath(ctx, x, y, w, h, r) {
    const radius = Math.min(r, w / 2, h / 2);
    ctx.beginPath();
    ctx.moveTo(x + radius, y);
    ctx.arcTo(x + w, y, x + w, y + h, radius);
    ctx.arcTo(x + w, y + h, x, y + h, radius);
    ctx.arcTo(x, y + h, x, y, radius);
    ctx.arcTo(x, y, x + w, y, radius);
    ctx.closePath();
}

function isStoreFrontPhotoInput(input) {
    return !!(input && (input.name === 'image_store_front' || input.name === 'image_new_store_front'));
}

/**
 * Compress non–Store Front photos (resize + JPEG) to cut upload size.
 * Larger photos are resized; Store Front uses same date-time stamp path.
 *
 * @param {Blob} blob
 * @param {{ maxEdge?: number, quality?: number, minBytes?: number }} [opts]
 * @returns {Promise<Blob>}
 */
async function compressImageBlob(blob, opts) {
    if (!blob) return blob;
    opts = opts || {};
    const maxEdge = opts.maxEdge || 1600;
    const quality = typeof opts.quality === 'number' ? opts.quality : 0.72;
    const minBytes = opts.minBytes || 380 * 1024; // skip if already small enough

    if (blob.size > 0 && blob.size <= minBytes) {
        // Still normalize to JPEG if PNG/WebP is huge in pixels
        try {
            const probe = await loadImageFromBlob(blob);
            const pw = probe.width || probe.naturalWidth || 0;
            const ph = probe.height || probe.naturalHeight || 0;
            if (typeof probe.close === 'function') {
                try { probe.close(); } catch (e) { /* ImageBitmap */ }
            }
            if (Math.max(pw, ph) <= maxEdge && blob.type === 'image/jpeg') {
                return blob;
            }
        } catch (e) {
            return blob;
        }
    }

    const photo = await loadImageFromBlob(blob);
    let w = photo.width || photo.naturalWidth || 0;
    let h = photo.height || photo.naturalHeight || 0;
    if (!w || !h) {
        if (typeof photo.close === 'function') {
            try { photo.close(); } catch (e) { /* ImageBitmap */ }
        }
        return blob;
    }

    const scale = Math.min(1, maxEdge / Math.max(w, h));
    const tw = Math.max(1, Math.round(w * scale));
    const th = Math.max(1, Math.round(h * scale));

    const canvas = document.createElement('canvas');
    canvas.width = tw;
    canvas.height = th;
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(photo, 0, 0, tw, th);

    if (typeof photo.close === 'function') {
        try { photo.close(); } catch (e) { /* ImageBitmap */ }
    }

    const out = await new Promise(function (resolve) {
        canvas.toBlob(function (b) { resolve(b || null); }, 'image/jpeg', quality);
    });

    // Prefer compressed if smaller; otherwise keep original
    if (!out) return blob;
    if (out.size < blob.size || blob.type !== 'image/jpeg') return out;
    return blob;
}

/**
 * Other images (Aadhaar, freezer sides, AMC freezer, IoT): stamp date-time only — no GPS/map.
 */
async function stampDateTimeOnlyOnBlob(blob) {
    if (!blob) return blob;
    const photo = await loadImageFromBlob(blob);
    const w = photo.width || photo.naturalWidth;
    const h = photo.height || photo.naturalHeight;
    if (!w || !h) return blob;

    const canvas = document.createElement('canvas');
    canvas.width = w;
    canvas.height = h;
    const ctx = canvas.getContext('2d');
    ctx.drawImage(photo, 0, 0, w, h);

    const when = formatGpsStampTimestamp(new Date());
    const ref = Math.min(w, h);
    const s = Math.max(0.75, Math.min(1.6, ref / 900));
    const pad = Math.round(16 * s);
    const fontSize = Math.round(22 * s);
    const panelH = Math.round(fontSize + pad * 1.8);

    ctx.font = `700 ${fontSize}px system-ui, -apple-system, Segoe UI, sans-serif`;
    const textW = Math.ceil(ctx.measureText(when).width) + pad * 2;
    const boxW = Math.min(w - pad * 2, Math.max(textW, Math.round(220 * s)));
    const boxX = pad;
    const boxY = h - panelH - pad;

    ctx.fillStyle = 'rgba(15, 23, 42, 0.72)';
    if (typeof roundRectPath === 'function') {
        roundRectPath(ctx, boxX, boxY, boxW, panelH, Math.round(10 * s));
        ctx.fill();
    } else {
        ctx.fillRect(boxX, boxY, boxW, panelH);
    }
    ctx.fillStyle = '#ffffff';
    ctx.textBaseline = 'middle';
    ctx.fillText(when, boxX + pad, boxY + panelH / 2);

    if (typeof photo.close === 'function') {
        try { photo.close(); } catch (e) { /* ImageBitmap */ }
    }

    return await new Promise((resolve) => {
        canvas.toBlob((b) => resolve(b || blob), 'image/jpeg', 0.92);
    });
}

/**
 * All photos → date-time stamp only (no GPS / map stamp on image).
 * Location auto-fill is only via Save my current location.
 */
async function finalizeCapturedPhoto(input, rawBlob, gps) {
    let blob = rawBlob;
    const storeFront = isStoreFrontPhotoInput(input);
    const label = imageFieldLabel(input);

    beginImageProcessing();
    setImageFieldLoading(
        input,
        true,
        'Processing photo…',
        label + ' · Date-time stamp'
    );

    try {
        setImageFieldLoading(input, true, 'Stamping date…', label + ' · Please wait');
        try {
            blob = await stampDateTimeOnlyOnBlob(rawBlob);
        } catch (e) {
            console.warn('Date-time stamp failed, using raw photo', e);
            blob = rawBlob;
        }

        setImageFieldLoading(input, true, 'Compressing…', label + ' · Reducing size');
        try {
            const before = blob.size || 0;
            blob = await compressImageBlob(blob, { maxEdge: 1600, quality: 0.72 });
            const after = blob.size || 0;
            const kb = Math.max(1, Math.round(after / 1024));
            const saved = before > after ? Math.round((1 - after / before) * 100) : 0;
            setImageFieldLoading(
                input,
                true,
                'Saving photo…',
                saved > 0 ? (label + ' · ' + kb + ' KB (−' + saved + '%)') : (label + ' · ' + kb + ' KB')
            );
        } catch (e) {
            console.warn('Compress failed, using stamped photo', e);
            setImageFieldLoading(input, true, 'Saving photo…', label);
        }

        const prefix = storeFront ? 'store_front_' : 'photo_';
        const file = new File([blob], prefix + Date.now() + '.jpg', { type: 'image/jpeg' });
        assignFileToInput(input, file);

        // Store Front keeps a short load — date EXIF fill continues on change
        if (!storeFront) {
            setImageFieldLoading(input, false);
            endImageProcessing();
        }
        return { file, gps: null };
    } catch (err) {
        setImageFieldLoading(input, false);
        endImageProcessing();
        throw err;
    }
}

function forceNativeCameraInput(input) {
    // Temporary capture-only input — avoids gallery chooser when possible
    const tmp = document.createElement('input');
    tmp.type = 'file';
    tmp.accept = 'image/*';
    tmp.setAttribute('capture', 'environment');
    tmp.style.display = 'none';
    document.body.appendChild(tmp);
    tmp.addEventListener('change', async function () {
        const file = tmp.files && tmp.files[0];
        tmp.remove();
        if (!file) return;
        try {
            await finalizeCapturedPhoto(input, file, null);
        } catch (e) {
            console.warn('Native capture stamp failed', e);
            beginImageProcessing();
            try {
                await assignProcessedPhotoFallback(input, file);
            } finally {
                setImageFieldLoading(input, false);
                endImageProcessing();
            }
        }
    });
    tmp.addEventListener('cancel', function () { tmp.remove(); });
    tmp.click();
}

/** Fallback when stamp pipeline fails — compress + save. */
async function assignProcessedPhotoFallback(input, file) {
    const label = imageFieldLabel(input);
    let outFile = file;
    setImageFieldLoading(input, true, 'Compressing…', label + ' · Reducing size');
    try {
        const compressed = await compressImageBlob(file, { maxEdge: 1600, quality: 0.72 });
        const prefix = isStoreFrontPhotoInput(input) ? 'store_front_' : 'photo_';
        outFile = new File([compressed], prefix + Date.now() + '.jpg', { type: 'image/jpeg' });
    } catch (err) {
        console.warn('Fallback compress failed', err);
    }
    setImageFieldLoading(input, true, 'Saving photo…', label);
    assignFileToInput(input, outFile);
}

function ensureCameraModal() {
    let modal = document.getElementById('camera-capture-modal');
    if (modal) return modal;

    modal = document.createElement('div');
    modal.id = 'camera-capture-modal';
    modal.className = 'camera-capture-modal';
    modal.setAttribute('aria-hidden', 'true');
    modal.innerHTML = `
        <div class="camera-capture-sheet" role="dialog" aria-modal="true" aria-label="Camera capture">
            <div class="camera-capture-top">
                <span class="camera-capture-title">Camera</span>
                <button type="button" class="camera-capture-close" aria-label="Close">&times;</button>
            </div>
            <video class="camera-capture-video" playsinline autoplay muted></video>
            <canvas class="camera-capture-canvas" hidden></canvas>
            <p class="camera-capture-hint">Rear camera · Date &amp; time stamp on all photos</p>
            <div class="camera-capture-actions">
                <button type="button" class="btn btn-secondary camera-capture-cancel">Cancel</button>
                <button type="button" class="btn btn-success camera-capture-shutter">Capture</button>
            </div>
        </div>
    `;
    document.body.appendChild(modal);
    return modal;
}

async function openLiveCameraCapture(input) {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        throw new Error('getUserMedia unavailable');
    }

    const modal = ensureCameraModal();
    const video = modal.querySelector('.camera-capture-video');
    const canvas = modal.querySelector('.camera-capture-canvas');
    const closeBtn = modal.querySelector('.camera-capture-close');
    const cancelBtn = modal.querySelector('.camera-capture-cancel');
    const shutterBtn = modal.querySelector('.camera-capture-shutter');

    stopActiveCameraStream();

    let stream;
    try {
        stream = await navigator.mediaDevices.getUserMedia({
            audio: false,
            video: {
                facingMode: { ideal: 'environment' },
                width: { ideal: 1920 },
                height: { ideal: 1080 }
            }
        });
    } catch (rearErr) {
        const denied = rearErr && (rearErr.name === 'NotAllowedError' || rearErr.name === 'PermissionDeniedError');
        if (denied) {
            throw rearErr;
        }
        try {
            // Fallback: any camera (still no gallery)
            stream = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: true
            });
        } catch (anyErr) {
            throw anyErr;
        }
    }
    activeCameraStream = stream;
    video.srcObject = stream;
    await video.play().catch(() => {});

    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');

    return new Promise((resolve) => {
        const cleanup = () => {
            stopActiveCameraStream();
            video.srcObject = null;
            modal.classList.remove('is-open');
            modal.setAttribute('aria-hidden', 'true');
            closeBtn.onclick = null;
            cancelBtn.onclick = null;
            shutterBtn.onclick = null;
        };

        const cancel = () => {
            cleanup();
            resolve(false);
        };

        closeBtn.onclick = cancel;
        cancelBtn.onclick = cancel;

        shutterBtn.onclick = async () => {
            shutterBtn.disabled = true;
            const originalLabel = shutterBtn.textContent;

            const w = video.videoWidth || 1280;
            const h = video.videoHeight || 720;
            canvas.width = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(video, 0, 0, w, h);

            shutterBtn.textContent = 'Stamping date…';
            canvas.toBlob(async function (blob) {
                try {
                    if (!blob) {
                        cleanup();
                        shutterBtn.disabled = false;
                        shutterBtn.textContent = originalLabel;
                        resolve(false);
                        return;
                    }
                    await finalizeCapturedPhoto(input, blob, null);
                    cleanup();
                    shutterBtn.disabled = false;
                    shutterBtn.textContent = originalLabel;
                    resolve(true);
                } catch (err) {
                    console.warn(err);
                    cleanup();
                    shutterBtn.disabled = false;
                    shutterBtn.textContent = originalLabel;
                    resolve(false);
                }
            }, 'image/jpeg', 0.92);
        };
    });
}

/** Pick existing photo from device gallery (must run inside a user click). */
function openGalleryForInput(input) {
    if (!input) return;
    const tmp = document.createElement('input');
    tmp.type = 'file';
    tmp.accept = 'image/jpeg,image/png,image/webp,image/*';
    // No capture attribute → opens gallery / file picker
    tmp.style.cssText = 'position:fixed;left:-9999px;top:0;opacity:0;width:1px;height:1px;';
    document.body.appendChild(tmp);
    tmp.addEventListener('change', async function () {
        const file = tmp.files && tmp.files[0];
        setTimeout(function () { try { tmp.remove(); } catch (e) { /* ignore */ } }, 0);
        if (!file) return;
        if (file.size > 10 * 1024 * 1024) {
            alert('File size exceeds 10MB limit.');
            return;
        }
        try {
            await finalizeCapturedPhoto(input, file, null);
        } catch (e) {
            console.warn('Gallery photo process failed', e);
            beginImageProcessing();
            try {
                await assignProcessedPhotoFallback(input, file);
            } finally {
                setImageFieldLoading(input, false);
                endImageProcessing();
            }
        }
    }, { once: true });
    tmp.click();
}

/**
 * Show Capture / Open Gallery sheet. Gallery opens in the same click
 * (browsers block file-picker after async await).
 */
function choosePhotoForInput(input) {
    if (!input) return;

    let modal = document.getElementById('photo-source-modal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'photo-source-modal';
        modal.className = 'photo-source-modal';
        modal.setAttribute('aria-hidden', 'true');
        modal.innerHTML = `
            <div class="photo-source-sheet" role="dialog" aria-modal="true" aria-labelledby="photo-source-title">
                <h3 id="photo-source-title">Add photo</h3>
                <p>Choose Capture (camera) or Open Gallery</p>
                <div class="photo-source-actions">
                    <button type="button" class="btn btn-primary" id="photo-source-camera">Capture</button>
                    <button type="button" class="btn btn-secondary" id="photo-source-gallery">Open Gallery</button>
                    <button type="button" class="btn btn-outline" id="photo-source-cancel">Cancel</button>
                </div>
            </div>
        `;
        document.body.appendChild(modal);
    }

    const cam = modal.querySelector('#photo-source-camera');
    const gal = modal.querySelector('#photo-source-gallery');
    const cancel = modal.querySelector('#photo-source-cancel');

    const closeChooser = function () {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
        cam.onclick = null;
        gal.onclick = null;
        cancel.onclick = null;
        modal.onclick = null;
    };

    cam.onclick = function (e) {
        e.preventDefault();
        e.stopPropagation();
        closeChooser();
        openCameraForInput(input);
    };
    gal.onclick = function (e) {
        e.preventDefault();
        e.stopPropagation();
        closeChooser();
        // Must stay synchronous with this click — do not await
        openGalleryForInput(input);
    };
    cancel.onclick = function (e) {
        e.preventDefault();
        e.stopPropagation();
        closeChooser();
    };
    modal.onclick = function (e) {
        if (e.target === modal) closeChooser();
    };

    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
}

async function openCameraForInput(input) {
    if (!input) return;
    input.setAttribute('capture', 'environment');
    input.setAttribute('accept', 'image/*');

    // Camera only — location is requested on Save my current location
    const camOk = await ensureCameraPermission();
    if (!camOk) return;

    // Prefer in-app rear camera (no gallery). Fallback to native capture.
    try {
        const ok = await openLiveCameraCapture(input);
        if (ok) return;
        // User cancelled live camera — do not open gallery
        return;
    } catch (err) {
        console.warn('Live camera unavailable', err);
        const denied = err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError');
        if (denied) {
            await showPermissionPopup({
                mode: 'denied',
                title: 'Allow Camera',
                body: cameraErrorMessage(err),
                steps: [
                    'Tap the lock / info icon in the address bar',
                    'Set Camera to Allow',
                    'Reload the page, then capture again'
                ],
                allowLabel: 'Try again',
                cancelLabel: 'Cancel'
            });
            return;
        }
        // Device / browser cannot use getUserMedia — try native capture intent
        forceNativeCameraInput(input);
    }
}

function clearImagePreview(previewContainer, input) {
    if (!previewContainer || !input) return;
    input.value = '';
    input.dataset.analyzing = '0';
    const img = previewContainer.querySelector('img');
    if (img) {
        img.removeAttribute('src');
        img.src = '';
    }
    previewContainer.style.display = 'none';
    const parentBox = input.closest('.upload-box');
    if (parentBox) {
        parentBox.classList.remove('has-preview');
        parentBox.classList.remove('is-invalid');
        parentBox.classList.remove('is-loading');
    }
    if (typeof setImageFieldLoading === 'function') {
        setImageFieldLoading(input, false);
    }
    if (isStoreFrontPhotoInput(input)) {
        const status = document.getElementById('store-front-exif-status');
        if (status) {
            status.style.display = 'none';
            status.textContent = '';
        }
        window.__pincodeSource = null;
        window.__locationSource = null;
    }
}

function ensurePreviewControls(previewContainer, input) {
    if (!previewContainer) return;

    if (!previewContainer.querySelector('.upload-remove-btn')) {
        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'upload-remove-btn';
        removeBtn.setAttribute('aria-label', 'Remove photo');
        removeBtn.title = 'Remove photo';
        removeBtn.innerHTML = '&times;';
        removeBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            clearImagePreview(previewContainer, input);
        });
        previewContainer.appendChild(removeBtn);
    }

    if (!previewContainer.querySelector('.upload-retake-btn')) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'upload-retake-btn';
        btn.innerHTML = '<span aria-hidden="true">↻</span> Retake';
        btn.title = 'Capture or open gallery';
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            choosePhotoForInput(input);
        });
        previewContainer.appendChild(btn);
    }
}

function initImageUploadPreviews() {
    const inputs = document.querySelectorAll('.upload-input');
    inputs.forEach(input => {
        const targetId = input.getAttribute('data-preview-target');
        const previewContainer = targetId ? document.getElementById(targetId) : null;
        const box = input.closest('.upload-box');

        // Camera only — block direct gallery file-picker on the hidden input
        input.setAttribute('capture', 'environment');
        input.setAttribute('accept', 'image/*');
        input.classList.add('upload-input-camera-only');

        if (box) {
            box.style.cursor = 'pointer';
            box.addEventListener('click', function (e) {
                if (e.target.closest('.upload-retake-btn, .upload-remove-btn, .upload-loading-overlay')) return;
                if (box.classList.contains('is-loading')) return;
                // Existing preview: use Retake / Remove only
                if (box.classList.contains('has-preview')) return;
                e.preventDefault();
                e.stopPropagation();
                try {
                    choosePhotoForInput(input);
                } catch (err) {
                    console.warn('Photo chooser failed, opening camera', err);
                    openCameraForInput(input);
                }
            });
        }

        // Block native input activation (gallery)
        input.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
        });

        if (previewContainer) {
            const img = previewContainer.querySelector('img');
            const hasSrc = img && img.getAttribute('src') && img.getAttribute('src') !== '';
            const visible = previewContainer.style.display !== 'none' && hasSrc;
            if (visible) {
                ensurePreviewControls(previewContainer, input);
                if (box) box.classList.add('has-preview');
            }
        }

        input.addEventListener('change', function () {
            const file = this.files[0];
            if (!file) return;

            if (file.size > 10 * 1024 * 1024) {
                alert('File size exceeds 10MB limit.');
                this.value = '';
                return;
            }

            const prev = previewContainer || document.getElementById(this.getAttribute('data-preview-target'));
            if (!prev) return;

            let img = prev.querySelector('img');
            if (!img) {
                img = document.createElement('img');
                img.alt = 'Preview';
                prev.insertBefore(img, prev.firstChild);
            }
            const reader = new FileReader();

            reader.onload = function (e) {
                img.src = e.target.result;
                prev.style.display = 'block';
                ensurePreviewControls(prev, input);
                const parentBox = input.closest('.upload-box');
                if (parentBox) parentBox.classList.add('has-preview');
            };

            reader.readAsDataURL(file);
        });
    });
}

// -------------------------------------------------------------
// Store Front photo → EXIF date/time only (location via Save my current location)
// -------------------------------------------------------------
function setExifStatus(message, type) {
    const el = document.getElementById('store-front-exif-status');
    if (!el) return;
    el.style.display = 'block';
    el.textContent = message;
    el.className = 'store-front-exif-status';
    if (type === 'ok') el.classList.add('is-ok');
    if (type === 'warn') el.classList.add('is-warn');
    if (type === 'err') el.classList.add('is-err');
}

/**
 * Resolve upload box for any image input (profile, edit, AMC).
 * @param {HTMLElement|string|null} inputOrBox
 */
function resolveUploadBox(inputOrBox) {
    if (!inputOrBox) {
        return document.getElementById('dropzone-new-store-front')
            || document.getElementById('dropzone-store-front')
            || document.querySelector('input[name="image_new_store_front"]')?.closest('.upload-box')
            || document.querySelector('input[name="image_store_front"]')?.closest('.upload-box');
    }
    if (typeof inputOrBox === 'string') {
        const el = document.getElementById(inputOrBox) || document.querySelector(inputOrBox);
        return el ? (el.classList?.contains('upload-box') ? el : el.closest('.upload-box')) : null;
    }
    if (inputOrBox.classList?.contains('upload-box')) return inputOrBox;
    return inputOrBox.closest?.('.upload-box') || null;
}

function ensureImageLoadingOverlay(inputOrBox) {
    const box = resolveUploadBox(inputOrBox);
    if (!box) return null;
    let overlay = box.querySelector('.upload-loading-overlay');
    if (!overlay) {
        overlay = document.createElement('div');
        overlay.className = 'upload-loading-overlay';
        overlay.innerHTML = `
            <div class="upload-loading-spinner" aria-hidden="true"></div>
            <div class="upload-loading-text">Processing photo…</div>
            <div class="upload-loading-sub">Please wait</div>
        `;
        box.appendChild(overlay);
    }
    return { box, overlay };
}

/** Loading overlay on any image upload field */
function setImageFieldLoading(inputOrBox, on, message, sub) {
    const refs = ensureImageLoadingOverlay(inputOrBox);
    if (!refs) return;
    const { box, overlay } = refs;
    const textEl = overlay.querySelector('.upload-loading-text');
    const subEl = overlay.querySelector('.upload-loading-sub');
    if (textEl && message) textEl.textContent = message;
    if (subEl) {
        if (sub === undefined || sub === null) {
            subEl.textContent = 'Please wait — do not leave this page';
            subEl.style.display = '';
        } else {
            subEl.textContent = sub;
            subEl.style.display = sub === '' ? 'none' : '';
        }
    }
    box.classList.toggle('is-loading', !!on);
    overlay.setAttribute('aria-busy', on ? 'true' : 'false');
    overlay.setAttribute('aria-hidden', on ? 'false' : 'true');

    box.querySelectorAll('.upload-retake-btn, .upload-remove-btn').forEach(btn => {
        btn.disabled = !!on;
    });
}

/** @deprecated use setImageFieldLoading — kept for Store Front analysis callers */
function setStoreFrontLoading(on, message, sub) {
    const input = document.querySelector('input[name="image_store_front"][data-analyzing="1"], input[name="image_new_store_front"][data-analyzing="1"]')
        || document.querySelector('#loc-new:not([style*="display: none"]) input[name="image_new_store_front"]')
        || document.querySelector('input[name="image_new_store_front"]')
        || document.querySelector('input[name="image_store_front"]');
    setImageFieldLoading(input || 'dropzone-store-front', on, message, sub || 'Date & time from photo');
}

function initImageProcessingSubmitGuard() {
    document.querySelectorAll('form').forEach(function (form) {
        if (!form.querySelector('.upload-input, input[type="file"][accept*="image"]')) return;
        if (form.dataset.imgProcessGuard === '1') return;
        form.dataset.imgProcessGuard = '1';
        form.addEventListener('submit', function (e) {
            if (!isAnyImageProcessing()) return;
            e.preventDefault();
            e.stopPropagation();
            alert('Please wait — a photo is still being processed and analyzed.');
        }, true);
    });
}

function setGpsPlaceText(text) {
    const el = document.getElementById('disp-place');
    if (el) el.textContent = text || 'Location unavailable';
}

function applyGpsToForm(lat, lng, accuracyLabel, placeText) {
    const latInput = document.getElementById('latitude');
    const lngInput = document.getElementById('longitude');
    const accInput = document.getElementById('gps_accuracy');
    const linkInput = document.getElementById('location_link');
    const dispLat = document.getElementById('disp-lat');
    const dispLng = document.getElementById('disp-lng');
    const dispAcc = document.getElementById('disp-acc');
    const pill = document.getElementById('gps-status-pill');

    // Lock so city autofill cannot overwrite Store Front GPS
    window.__locationSource = 'gps';
    window.__pincodeSource = window.__pincodeSource === 'geocode' ? 'geocode' : 'gps';

    if (latInput) latInput.value = Number(lat).toFixed(6);
    if (lngInput) lngInput.value = Number(lng).toFixed(6);
    if (accInput) accInput.value = typeof accuracyLabel === 'number' ? accuracyLabel : (accuracyLabel || '');
    const mapsLink = mapsLinkForCoords(lat, lng);
    if (linkInput) linkInput.value = mapsLink;
    if (dispLat) dispLat.textContent = Number(lat).toFixed(5);
    if (dispLng) dispLng.textContent = Number(lng).toFixed(5);
    if (dispAcc) {
        dispAcc.textContent = typeof accuracyLabel === 'number'
            ? ('± ' + Number(accuracyLabel).toFixed(0) + ' m')
            : (accuracyLabel || '—');
    }
    if (placeText) setGpsPlaceText(placeText);
    if (typeof updateCurrentLocationLinkDisplay === 'function') {
        updateCurrentLocationLinkDisplay(lat, lng, mapsLink);
    }

    if (pill) {
        pill.innerHTML = placeText ? '✓ Location found' : '✓ GPS Captured';
        pill.style.backgroundColor = '#dcfce7';
        pill.style.color = '#15803d';
    }

    if (window.leafletMap && window.leafletMarker) {
        const ll = L.latLng(lat, lng);
        window.leafletMarker.setLatLng(ll);
        window.leafletMap.setView(ll, 16);
    }
}

function findZoneForStateName(stateName) {
    const geo = window.GEO_HIERARCHY;
    if (!geo || !stateName) return null;
    const needle = String(stateName).toLowerCase();
    for (const zone of Object.keys(geo)) {
        for (const state of Object.keys(geo[zone])) {
            if (state.toLowerCase() === needle || state.toLowerCase().includes(needle) || needle.includes(state.toLowerCase())) {
                return { zone, state };
            }
        }
    }
    return null;
}

function isValidIndianPincode(pin) {
    return /^[1-9]\d{5}$/.test(String(pin || ''));
}

/**
 * Extract Indian PIN — prefer structured postcode only.
 * Avoid scraping random 6-digit numbers from display_name (often wrong).
 */
function extractIndianPincode(address, displayName) {
    let pin = String((address && address.postcode) || '').replace(/\D/g, '');
    if (pin.length > 6) pin = pin.slice(0, 6);
    if (isValidIndianPincode(pin)) return pin;

    // Only trust postcode if it appears as its own token near end of display_name
    const dn = String(displayName || '');
    const m = dn.match(/(?:^|,\s*)([1-9]\d{5})(?:\s*,|\s*$)/);
    return m && isValidIndianPincode(m[1]) ? m[1] : '';
}

/** City-master default PIN (e.g. Ahmedabad→380058) — often wrong for exact store. */
function getCityMasterPincode(cityName) {
    if (!cityName) return '';
    const preferredZone = (document.getElementById('zone') || {}).value || '';
    if (typeof findCityMatch === 'function') {
        const match = findCityMatch(String(cityName).trim(), preferredZone);
        if (match && match.pin && isValidIndianPincode(match.pin)) return match.pin;
    }
    return '';
}

/**
 * BigDataCloud reverse geocode (no API key) — PIN often city-level in India.
 */
async function fetchBigDataCloudPostcode(lat, lng) {
    const url = 'https://api.bigdatacloud.net/data/reverse-geocode-client'
        + '?latitude=' + encodeURIComponent(lat)
        + '&longitude=' + encodeURIComponent(lng)
        + '&localityLanguage=en';
    const res = await fetch(url);
    if (!res.ok) throw new Error('BDC geocode failed');
    const data = await res.json();
    let pin = String(data.postcode || data.postalCode || '').replace(/\D/g, '');
    if (pin.length > 6) pin = pin.slice(0, 6);
    return {
        pin: isValidIndianPincode(pin) ? pin : '',
        city: data.city || data.locality || data.localityInfo?.administrative?.[3]?.name || '',
        state: data.principalSubdivision || '',
        raw: data
    };
}

/** Haversine distance in meters */
function distanceMeters(lat1, lng1, lat2, lng2) {
    const toRad = (d) => (d * Math.PI) / 180;
    const R = 6371000;
    const dLat = toRad(lat2 - lat1);
    const dLng = toRad(lng2 - lng1);
    const a = Math.sin(dLat / 2) ** 2
        + Math.cos(toRad(lat1)) * Math.cos(toRad(lat2)) * Math.sin(dLng / 2) ** 2;
    return 2 * R * Math.asin(Math.min(1, Math.sqrt(a)));
}

/**
 * Nearest OpenStreetMap postal_code / addr:postcode near lat,lng.
 * Usually more accurate for Indian street PIN than city-level reverse geocode.
 */
async function fetchNearestOsmPostcode(lat, lng, radiusM) {
    const radius = radiusM || 1200;
    const query = '[out:json][timeout:12];'
        + '('
        + 'node["postal_code"](around:' + radius + ',' + lat + ',' + lng + ');'
        + 'way["postal_code"](around:' + radius + ',' + lat + ',' + lng + ');'
        + 'node["addr:postcode"](around:' + radius + ',' + lat + ',' + lng + ');'
        + 'way["addr:postcode"](around:' + radius + ',' + lat + ',' + lng + ');'
        + ');'
        + 'out center tags;';
    const endpoints = [
        'https://overpass-api.de/api/interpreter',
        'https://overpass.kumi.systems/api/interpreter'
    ];
    let elements = [];
    for (let i = 0; i < endpoints.length; i++) {
        try {
            const res = await fetch(endpoints[i], {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                body: 'data=' + encodeURIComponent(query)
            });
            if (!res.ok) continue;
            const json = await res.json();
            elements = (json && json.elements) || [];
            if (elements.length) break;
        } catch (e) {
            console.warn('Overpass PIN lookup failed', e);
        }
    }
    if (!elements.length) return { pin: '', dist: null };

    let best = null;
    elements.forEach(function (el) {
        const tags = el.tags || {};
        let pin = String(tags.postal_code || tags['addr:postcode'] || '').replace(/\D/g, '');
        if (pin.length > 6) pin = pin.slice(0, 6);
        if (!isValidIndianPincode(pin)) return;
        const elat = el.lat != null ? el.lat : (el.center && el.center.lat);
        const elng = el.lon != null ? el.lon : (el.center && el.center.lon);
        if (elat == null || elng == null) return;
        const dist = distanceMeters(lat, lng, elat, elng);
        if (!best || dist < best.dist) {
            best = { pin: pin, dist: dist };
        }
    });
    return best || { pin: '', dist: null };
}

/**
 * Pick best Indian PIN: prefer nearby OSM postal_code, skip city-master defaults.
 */
async function resolveBestIndianPincode(lat, lng, nominatimData, cityHint) {
    const cityDefault = getCityMasterPincode(cityHint || '');
    const candidates = [];

    // 1) OSM nearest postal code (best street-level source)
    try {
        const osm = await fetchNearestOsmPostcode(lat, lng, 1500);
        if (osm.pin) {
            candidates.push({
                pin: osm.pin,
                score: (osm.dist != null && osm.dist <= 400) ? 100
                    : (osm.dist != null && osm.dist <= 900) ? 85 : 70,
                source: 'osm'
            });
        }
    } catch (e) {
        console.warn('OSM PIN failed', e);
    }

    // 2) BigDataCloud
    try {
        const bdc = await fetchBigDataCloudPostcode(lat, lng);
        if (bdc.pin) {
            let score = 55;
            if (bdc.pin === cityDefault) score = 15; // city default — weak
            candidates.push({ pin: bdc.pin, score: score, source: 'bdc' });
        }
    } catch (e) {
        console.warn('BDC PIN failed', e);
    }

    // 3) Nominatim structured postcode
    const nomPin = extractIndianPincode(
        (nominatimData && nominatimData.address) || {},
        (nominatimData && nominatimData.display_name) || ''
    );
    if (nomPin) {
        let score = 40;
        if (nomPin === cityDefault) score = 10;
        candidates.push({ pin: nomPin, score: score, source: 'nominatim' });
    }

    if (!candidates.length) return { pin: '', source: '', weak: true };

    candidates.sort(function (a, b) { return b.score - a.score; });
    const top = candidates[0];

    // Reject weak city-default-only guesses — leave blank for manual entry
    if (top.pin === cityDefault && top.score < 60) {
        return { pin: '', source: top.source, weak: true, cityDefault: cityDefault };
    }
    return { pin: top.pin, source: top.source, weak: top.score < 50, cityDefault: cityDefault };
}

function fillLocationFromAddress(address, displayName) {
    if (!address) return;

    const roadBits = [
        address.house_number,
        address.road,
        address.pedestrian,
        address.neighbourhood,
        address.suburb,
        address.residential
    ].filter(Boolean).join(', ');

    const city = address.city
        || address.town
        || address.village
        || address.municipality
        || address.city_district
        || address.county
        || address.state_district
        || '';
    const state = address.state || '';
    const pin = extractIndianPincode(address, displayName);

    const addressEl = document.getElementById('address');
    const cityEl = document.getElementById('city');
    const stateEl = document.getElementById('state');
    const pinEl = document.getElementById('pincode');
    const zoneEl = document.getElementById('zone');

    // Lock location + PIN so city master cannot overwrite photo GPS / address
    window.__locationSource = 'geocode';
    window.__pincodeSource = 'geocode';

    // Set PIN first (before city) so city autofill cannot replace GPS PIN
    if (pinEl && /^[1-9]\d{5}$/.test(pin)) {
        pinEl.value = pin;
        pinEl.dispatchEvent(new Event('input', { bubbles: true }));
    }

    if (addressEl && (roadBits || displayName)) {
        addressEl.value = roadBits || displayName;
        addressEl.dispatchEvent(new Event('input', { bubbles: true }));
    }
    if (stateEl && state) {
        stateEl.value = state;
        stateEl.dispatchEvent(new Event('input', { bubbles: true }));
        stateEl.dispatchEvent(new Event('change', { bubbles: true }));
    }
    if (cityEl && city) {
        cityEl.value = city;
        cityEl.dispatchEvent(new Event('input', { bubbles: true }));
        cityEl.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // Re-apply geocode PIN + address after city handlers (city master must not win)
    if (pinEl && /^[1-9]\d{5}$/.test(pin)) {
        pinEl.value = pin;
        window.__pincodeSource = 'geocode';
        window.__locationSource = 'geocode';
        pinEl.dispatchEvent(new Event('input', { bubbles: true }));
    }
    if (addressEl && (roadBits || displayName)) {
        addressEl.value = roadBits || displayName;
    }

    const matched = findZoneForStateName(state);
    if (zoneEl && matched && !zoneEl.disabled) {
        // Avoid wiping city: set zone suggestions without clearing geocoded city
        const prevCity = cityEl ? cityEl.value : '';
        zoneEl.value = matched.zone;
        if (typeof window.refreshZoneCitySuggestions === 'function') {
            window.refreshZoneCitySuggestions(matched.zone);
        } else {
            zoneEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (stateEl && matched.state) {
            stateEl.value = matched.state;
        }
        // Restore city after zone handlers (zone change used to clear city)
        if (cityEl && (city || prevCity)) {
            cityEl.value = city || prevCity;
            cityEl.dispatchEvent(new Event('input', { bubbles: true }));
            cityEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    // Zone/city handlers may run again — restore geocode fields
    window.__locationSource = 'geocode';
    window.__pincodeSource = 'geocode';
    if (pinEl && /^[1-9]\d{5}$/.test(pin)) {
        pinEl.value = pin;
    }
    if (addressEl && (roadBits || displayName)) {
        addressEl.value = roadBits || displayName;
    }
    if (cityEl && city) {
        cityEl.value = city;
    }
    if (stateEl && state) {
        stateEl.value = state;
    }

    // Ensure location_code / ID preview refresh after GPS fill
    if (typeof window.updateFreezerIdPreview === 'function') {
        window.updateFreezerIdPreview();
    }
}

function formatPlaceLabel(data) {
    if (!data) return '';
    const a = data.address || {};
    const short = [
        a.road || a.pedestrian || a.neighbourhood || a.suburb,
        a.city || a.town || a.village || a.county,
        a.state,
        a.postcode
    ].filter(Boolean).join(', ');
    return short || data.display_name || '';
}

async function reverseGeocodeAndFill(lat, lng) {
    // Nominatim → address lines; OSM nearby postal_code → better Indian PIN
    const fetchRev = async (zoom) => {
        const url = `https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&addressdetails=1&zoom=${zoom}`;
        const res = await fetch(url, { headers: { Accept: 'application/json' } });
        if (!res.ok) throw new Error('Geocode failed (' + res.status + ')');
        return res.json();
    };

    let data = await fetchRev(18);
    const cityHint = (data.address && (
        data.address.city || data.address.town || data.address.village || data.address.suburb
    )) || '';

    const pinResult = await resolveBestIndianPincode(lat, lng, data, cityHint);
    let pin = pinResult.pin || '';

    // Inject chosen PIN into address object before fill
    const address = Object.assign({}, data.address || {});
    if (isValidIndianPincode(pin)) {
        address.postcode = pin;
    } else {
        // Don't invent / force wrong city-default PIN — leave blank for manual entry
        delete address.postcode;
    }

    fillLocationFromAddress(address, data.display_name || '');

    // Hard-set final PIN after city handlers (and clear city-default wrong guesses)
    const applyFinalPin = function () {
        const pinEl = document.getElementById('pincode');
        if (!pinEl) return;
        window.__locationSource = 'geocode';
        window.__pincodeSource = 'geocode';
        if (isValidIndianPincode(pin)) {
            pinEl.value = pin;
            pinEl.dispatchEvent(new Event('input', { bubbles: true }));
        } else {
            // Clear city-master default if geocoders could not find a reliable PIN
            const cityDefault = getCityMasterPincode((document.getElementById('city') || {}).value || '');
            if (!pinEl.value || pinEl.value === cityDefault) {
                pinEl.value = '';
            }
        }
    };
    applyFinalPin();
    // Beat delayed city/zone handlers that may still race
    setTimeout(applyFinalPin, 0);
    setTimeout(applyFinalPin, 250);

    const place = formatPlaceLabel(Object.assign({}, data, { address }));
    if (place) {
        setGpsPlaceText(
            pinResult.weak || !pin
                ? (place + (pin ? '' : ' · PIN: enter manually'))
                : place
        );
    }
    if (!pin && typeof setExifStatus === 'function') {
        setExifStatus('Address filled — PIN not sure from GPS. Please enter PIN manually.', 'warn');
    }
    return data;
}

function setInstallDateValue(dateObj) {
    const dateEl = document.getElementById('installation_date');
    if (!dateEl || !dateObj || Number.isNaN(dateObj.getTime())) return false;
    const yyyy = dateObj.getFullYear();
    const mm = String(dateObj.getMonth() + 1).padStart(2, '0');
    const dd = String(dateObj.getDate()).padStart(2, '0');
    dateEl.value = `${yyyy}-${mm}-${dd}`;
    dateEl.dispatchEvent(new Event('change', { bubbles: true }));
    dateEl.dispatchEvent(new Event('input', { bubbles: true }));
    return true;
}

function fillInstallDateFromExif(exif) {
    const raw = exif && (exif.DateTimeOriginal || exif.CreateDate || exif.ModifyDate);
    if (!raw) return false;

    let d = null;
    if (raw instanceof Date) {
        d = raw;
    } else if (typeof raw === 'string') {
        const normalized = raw.replace(/^(\d{4}):(\d{2}):(\d{2})/, '$1-$2-$3');
        d = new Date(normalized);
    }
    return setInstallDateValue(d);
}

function fillInstallDateToday() {
    return setInstallDateValue(new Date());
}

function getDevicePosition() {
    return new Promise((resolve, reject) => {
        if (!navigator.geolocation) {
            reject(new Error('Geolocation not supported'));
            return;
        }
        navigator.geolocation.getCurrentPosition(resolve, reject, {
            enableHighAccuracy: true,
            timeout: 25000,
            maximumAge: 15000
        });
    });
}

async function fillPlaceFromCoords(lat, lng, accuracyLabel) {
    if (typeof window.resolveGpsPlace === 'function') {
        await window.resolveGpsPlace(lat, lng, accuracyLabel);
        return;
    }
    applyGpsToForm(lat, lng, accuracyLabel);
    await reverseGeocodeAndFill(lat, lng);
}

async function fillLocationFromDeviceGps() {
    setStoreFrontLoading(true, 'Getting live GPS…', 'Phone location (camera photos have no EXIF GPS)');
    try {
        const pos = await getDevicePosition();
        const lat = pos.coords.latitude;
        const lng = pos.coords.longitude;
        const acc = pos.coords.accuracy;
        setStoreFrontLoading(true, 'Finding place…', 'Address, city, PIN & zone');
        await fillPlaceFromCoords(lat, lng, acc);
        return { lat, lng, acc };
    } catch (geoErr) {
        setStoreFrontLoading(false);
        await showPermissionPopup({
            mode: 'denied',
            title: 'Location needed',
            body: geoErrorMessage(geoErr),
            steps: [
                'Allow Location when the browser asks',
                'Or enable Location in site settings (lock icon)',
                'Retake Store Front photo after allowing'
            ],
            allowLabel: 'OK',
            cancelLabel: 'Close'
        });
        throw geoErr;
    }
}

function initStoreFrontExifAutofill() {
    const inputs = document.querySelectorAll('input[name="image_store_front"], input[name="image_new_store_front"]');
    if (!inputs.length) return;

    const pinEl = document.getElementById('pincode');
    if (pinEl && !pinEl.dataset.pinSourceBound) {
        pinEl.dataset.pinSourceBound = '1';
        pinEl.addEventListener('input', function () {
            // User typed PIN manually — allow it to stick
            if (document.activeElement === pinEl) {
                window.__pincodeSource = 'manual';
            }
        });
    }

    inputs.forEach(function (input) {
    if (input.dataset.storeFrontExifBound === '1') return;
    input.dataset.storeFrontExifBound = '1';

    input.addEventListener('change', async function () {
        const file = this.files && this.files[0];
        if (!file) return;

        // Skip re-entry while analysis already running for this input
        if (input.dataset.analyzing === '1') return;
        input.dataset.analyzing = '1';

        const box = input.closest('.upload-box')
            || document.getElementById(input.name === 'image_new_store_front' ? 'dropzone-new-store-front' : 'dropzone-store-front');
        if (box) box.classList.remove('is-invalid');

        const ownedCount = (window.__imageProcessingCount || 0) < 1;
        if (ownedCount) beginImageProcessing();

        setStoreFrontLoading(true, 'Reading photo date…', 'Date & time only');
        setExifStatus('Saving photo date & time…', 'warn');

        let dateFilled = false;

        try {
            if (typeof exifr !== 'undefined') {
                try {
                    const exif = await exifr.parse(file, [
                        'DateTimeOriginal', 'CreateDate', 'ModifyDate'
                    ]);
                    dateFilled = fillInstallDateFromExif(exif || {});
                } catch (exifErr) {
                    console.warn('EXIF date read failed', exifErr);
                }
            }

            // No GPS / location from image — use Save my current location for that
            window.__captureGps = null;

            if (!dateFilled) {
                fillInstallDateToday();
                dateFilled = true;
            }

            setExifStatus('Photo date & time saved. Use Save my current location for GPS / address.', 'ok');
            setStoreFrontLoading(false);
        } catch (err) {
            console.warn('Store front date fill failed', err);
            if (!dateFilled) fillInstallDateToday();
            setExifStatus('Photo saved. Date set to today. Use Save my current location for GPS.', 'warn');
        } finally {
            setStoreFrontLoading(false);
            endImageProcessing();
            input.dataset.analyzing = '0';
        }
    });
    });
}

// -------------------------------------------------------------
// Image Gallery Lightbox (prev / next / download)
// -------------------------------------------------------------
function initLightbox() {
    const images = Array.from(document.querySelectorAll('.lightbox-trigger'));
    if (!images.length) return;

    let currentIndex = 0;

    let modal = document.getElementById('lightbox-modal');
    if (!modal) {
        modal = document.createElement('div');
        modal.id = 'lightbox-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-label', 'Photo gallery');
        modal.style.cssText = `
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.92);
            z-index: 1000;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            cursor: default;
        `;
        modal.innerHTML = `
            <button type="button" id="lightbox-prev" aria-label="Previous photo" style="position:absolute;left:0.75rem;top:50%;transform:translateY(-50%);width:48px;height:48px;border-radius:999px;border:none;background:rgba(255,255,255,0.12);color:#fff;font-size:1.75rem;cursor:pointer;z-index:2;line-height:1;">&#8249;</button>
            <button type="button" id="lightbox-next" aria-label="Next photo" style="position:absolute;right:0.75rem;top:50%;transform:translateY(-50%);width:48px;height:48px;border-radius:999px;border:none;background:rgba(255,255,255,0.12);color:#fff;font-size:1.75rem;cursor:pointer;z-index:2;line-height:1;">&#8250;</button>
            <div id="lightbox-panel" style="position: relative; max-width: 90vw; max-height: 90vh; text-align: center;">
                <button type="button" id="lightbox-close" aria-label="Close" style="position: absolute; top: -44px; right: 0; background: none; border: none; color: white; font-size: 2rem; cursor: pointer; line-height: 1;">&times;</button>
                <div id="lightbox-counter" style="position:absolute;top:-40px;left:0;color:#cbd5e1;font-size:0.85rem;font-weight:600;"></div>
                <img id="lightbox-img" src="" alt="" style="max-width: 100%; max-height: 78vh; border-radius: 8px; box-shadow: 0 0 30px rgba(0,0,0,0.8); display: block; margin: auto;">
                <p id="lightbox-caption" style="color: #ffffff; text-align: center; margin: 0.75rem 0 0.65rem; font-weight: 600; font-size: 0.95rem;"></p>
                <a id="lightbox-download" href="#" download style="display: inline-flex; align-items: center; gap: 0.4rem; background: #0284c7; color: #fff; text-decoration: none; font-weight: 700; font-size: 0.85rem; padding: 0.55rem 1rem; border-radius: 8px; border: none; cursor: pointer;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                        <polyline points="7 10 12 15 17 10"/>
                        <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                    Download image
                </a>
            </div>
        `;
        document.body.appendChild(modal);

        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeGallery();
        });
        const panel = document.getElementById('lightbox-panel');
        if (panel) {
            panel.addEventListener('click', function (e) {
                e.stopPropagation();
            });
        }
        const closeBtn = document.getElementById('lightbox-close');
        if (closeBtn) {
            closeBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                closeGallery();
            });
        }
        const prevBtn = document.getElementById('lightbox-prev');
        const nextBtn = document.getElementById('lightbox-next');
        if (prevBtn) {
            prevBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                showGalleryAt(currentIndex - 1);
            });
        }
        if (nextBtn) {
            nextBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                showGalleryAt(currentIndex + 1);
            });
        }
        document.addEventListener('keydown', function (e) {
            if (!modal || modal.style.display !== 'flex') return;
            if (e.key === 'Escape') closeGallery();
            if (e.key === 'ArrowLeft') showGalleryAt(currentIndex - 1);
            if (e.key === 'ArrowRight') showGalleryAt(currentIndex + 1);
        });
    }

    const lightboxImg = document.getElementById('lightbox-img');
    const lightboxCap = document.getElementById('lightbox-caption');
    const lightboxDl = document.getElementById('lightbox-download');
    const lightboxCounter = document.getElementById('lightbox-counter');
    const prevBtn = document.getElementById('lightbox-prev');
    const nextBtn = document.getElementById('lightbox-next');

    function lightboxFilename(src, caption) {
        try {
            const path = (src || '').split('?')[0];
            const base = path.substring(path.lastIndexOf('/') + 1) || 'photo.jpg';
            if (/\.(jpe?g|png|webp|gif|svg)$/i.test(base)) return base;
        } catch (e) { /* ignore */ }
        const safe = String(caption || 'photo').replace(/[^\w\-]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 60);
        return (safe || 'photo') + '.jpg';
    }

    function closeGallery() {
        modal.style.display = 'none';
        document.body.style.overflow = '';
    }

    function showGalleryAt(index) {
        if (!images.length) return;
        currentIndex = ((index % images.length) + images.length) % images.length;
        const el = images[currentIndex];
        const src = el.currentSrc || el.src;
        const caption = el.getAttribute('data-caption') || el.alt || '';
        lightboxImg.src = src;
        lightboxCap.textContent = caption;
        if (lightboxCounter) {
            lightboxCounter.textContent = (currentIndex + 1) + ' / ' + images.length;
        }
        if (lightboxDl) {
            lightboxDl.href = src;
            lightboxDl.setAttribute('download', lightboxFilename(src, caption));
        }
        const multi = images.length > 1;
        if (prevBtn) prevBtn.style.display = multi ? 'block' : 'none';
        if (nextBtn) nextBtn.style.display = multi ? 'block' : 'none';
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }

    async function downloadLightboxImage(e) {
        e.preventDefault();
        e.stopPropagation();
        const src = lightboxImg && lightboxImg.src;
        if (!src) return;
        const filename = lightboxFilename(src, lightboxCap ? lightboxCap.textContent : '');
        try {
            const res = await fetch(src, { credentials: 'same-origin' });
            const blob = await res.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = filename;
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
        } catch (err) {
            const a = document.createElement('a');
            a.href = src;
            a.download = filename;
            a.target = '_blank';
            a.rel = 'noopener';
            document.body.appendChild(a);
            a.click();
            a.remove();
        }
    }

    if (lightboxDl && !lightboxDl.dataset.bound) {
        lightboxDl.dataset.bound = '1';
        lightboxDl.addEventListener('click', downloadLightboxImage);
    }

    images.forEach(function (img, idx) {
        img.style.cursor = 'zoom-in';
        if (img.dataset.galleryBound) return;
        img.dataset.galleryBound = '1';
        img.addEventListener('click', function (e) {
            e.stopPropagation();
            showGalleryAt(idx);
        });
    });
}

// -------------------------------------------------------------
// WhatsApp-style location share (maps pin link)
// -------------------------------------------------------------
function mapsLinkForCoords(lat, lng) {
    return 'https://maps.google.com/?q=' + encodeURIComponent(Number(lat) + ',' + Number(lng));
}

/** Show / update Current location link strip (Maps URL + copy). */
function updateCurrentLocationLinkDisplay(lat, lng, url) {
    const mapsUrl = url || (Number.isFinite(Number(lat)) && Number.isFinite(Number(lng))
        ? mapsLinkForCoords(lat, lng)
        : '');
    const box = document.getElementById('current-location-link-box');
    const linkEl = document.getElementById('current-location-link');
    const copyBtn = document.getElementById('btn-copy-location-link');
    const latlngEl = document.getElementById('current-location-latlng');
    const linkInput = document.getElementById('location_link');
    const capturedAt = document.getElementById('gps_captured_at');

    if (mapsUrl && linkInput) linkInput.value = mapsUrl;
    if (capturedAt && !capturedAt.value) {
        const d = new Date();
        const pad = function (n) { return String(n).padStart(2, '0'); };
        capturedAt.value = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
            + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
    }

    if (box && linkEl && mapsUrl) {
        linkEl.href = mapsUrl;
        linkEl.textContent = mapsUrl;
        box.hidden = false;
        if (copyBtn) {
            copyBtn.setAttribute('data-copy', mapsUrl);
            copyBtn.dataset.copy = mapsUrl;
        }
    }
    if (latlngEl && Number.isFinite(Number(lat)) && Number.isFinite(Number(lng))) {
        latlngEl.hidden = false;
        latlngEl.textContent = 'Lat ' + Number(lat).toFixed(6) + ' · Lng ' + Number(lng).toFixed(6);
    }
}

/** Show Share only after location is saved — same coords/link, no new GPS fetch. */
function revealShareLocationButton(lat, lng, url) {
    const mapsUrl = url || (Number.isFinite(Number(lat)) && Number.isFinite(Number(lng))
        ? mapsLinkForCoords(lat, lng)
        : '');
    document.querySelectorAll('.js-share-location-btn, [data-share-location="saved"]').forEach(function (btn) {
        if (Number.isFinite(Number(lat))) btn.setAttribute('data-wa-lat', String(Number(lat)));
        if (Number.isFinite(Number(lng))) btn.setAttribute('data-wa-lng', String(Number(lng)));
        if (mapsUrl) btn.setAttribute('data-wa-url', mapsUrl);
        btn.hidden = false;
        btn.style.display = '';
        btn.removeAttribute('disabled');
        btn.classList.add('is-ready', 'loc-share-trigger');
        const panel = btn.closest('.loc-save-panel, .gps-capture-widget');
        if (panel) panel.classList.add('is-located');
    });
    const pill = document.getElementById('gps-status-pill');
    if (pill) {
        pill.textContent = '✓ Set';
        pill.style.backgroundColor = '#dcfce7';
        pill.style.color = '#15803d';
        delete pill.dataset.prevText;
    }
    updateCurrentLocationLinkDisplay(lat, lng, mapsUrl);
}

function hasSavedLocationOnForm() {
    const latEl = document.getElementById('latitude');
    const lngEl = document.getElementById('longitude');
    const linkEl = document.getElementById('location_link');
    const lat = parseFloat(latEl && latEl.value);
    const lng = parseFloat(lngEl && lngEl.value);
    const url = (linkEl && linkEl.value) || '';
    return (Number.isFinite(lat) && Number.isFinite(lng)) || !!url;
}

/** Loading under status / Share+Save actions */
function resolveGpsProcessLoadingEl(anchorEl) {
    if (anchorEl && anchorEl.closest) {
        const wrap = anchorEl.closest('.gps-capture-widget, .sp-map-actions-wrap, .card-header, .card');
        const local = wrap && wrap.querySelector('.gps-process-loading');
        if (local) return local;
    }
    return document.getElementById('gps-process-loading')
        || document.querySelector('.gps-process-loading');
}

function setGpsProcessLoading(on, message, anchorEl) {
    const el = resolveGpsProcessLoadingEl(anchorEl);
    if (el) {
        const textEl = el.querySelector('.gps-process-text');
        if (textEl) textEl.textContent = message || (on ? 'Processing…' : textEl.textContent);
        if (on) {
            el.hidden = false;
            el.classList.add('is-on');
            el.classList.remove('is-done');
        }
        // When turning off: keep section open if caller already set a done state
        // (use setGpsProcessDone for success — do not hide here unless forced)
    }
    document.querySelectorAll('[data-save-current-location], [data-share-location], [data-wa-share-location]').forEach(function (b) {
        if (!anchorEl || !b.closest || !anchorEl.closest) {
            b.disabled = !!on;
            return;
        }
        const sameWrap = b.closest('.gps-capture-widget, .sp-map-actions-wrap, .card')
            === anchorEl.closest('.gps-capture-widget, .sp-map-actions-wrap, .card');
        if (sameWrap || !anchorEl.closest('.gps-capture-widget, .sp-map-actions-wrap, .card')) {
            b.disabled = !!on;
        }
    });
}

/** Keep the Store-location strip open with recorded / success text (do not disappear). */
function setGpsProcessDone(message, anchorEl) {
    const el = resolveGpsProcessLoadingEl(anchorEl);
    if (!el) return;
    const textEl = el.querySelector('.gps-process-text');
    if (textEl) textEl.textContent = message || 'Location recorded';
    el.hidden = false;
    el.classList.add('is-on', 'is-done');
    // re-enable buttons
    document.querySelectorAll('[data-save-current-location], [data-share-location], [data-wa-share-location]').forEach(function (b) {
        b.disabled = false;
    });
}

function whatsAppShareUrl(text, phone) {
    let digits = String(phone || '').replace(/\D/g, '');
    if (digits.length === 10) digits = '91' + digits;
    if (digits.length === 12 && digits.startsWith('91')) {
        return 'https://wa.me/' + digits + '?text=' + encodeURIComponent(text);
    }
    return 'https://wa.me/?text=' + encodeURIComponent(text);
}

function buildLocationSharePayload(opts) {
    const lat = Number(opts && opts.lat);
    const lng = Number(opts && opts.lng);
    const title = String((opts && opts.title) || 'Current location').trim() || 'Current location';
    const address = String((opts && opts.address) || '').trim();
    const maps = (opts && opts.url) || (Number.isFinite(lat) && Number.isFinite(lng) ? mapsLinkForCoords(lat, lng) : '');
    let text = '📍 ' + title + '\n';
    if (address) text += address + '\n';
    if (Number.isFinite(lat) && Number.isFinite(lng)) {
        text += 'Lat: ' + lat.toFixed(6) + ', Lng: ' + lng.toFixed(6) + '\n';
    }
    if (maps) text += maps;
    return { title: title, text: text, url: maps, lat: lat, lng: lng, phone: (opts && opts.phone) || '' };
}

async function copyTextToClipboard(text) {
    if (!text) return false;
    try {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            await navigator.clipboard.writeText(text);
            return true;
        }
    } catch (e) { /* fallback */ }
    try {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.cssText = 'position:fixed;left:-9999px;top:0;';
        document.body.appendChild(ta);
        ta.select();
        const ok = document.execCommand('copy');
        ta.remove();
        return ok;
    } catch (e2) {
        prompt('Copy this link:', text);
        return false;
    }
}

function ensureLocationShareSheet() {
    let modal = document.getElementById('location-share-sheet');
    if (modal) return modal;

    modal = document.createElement('div');
    modal.id = 'location-share-sheet';
    modal.className = 'loc-share-modal';
    modal.setAttribute('aria-hidden', 'true');
    modal.innerHTML = `
        <div class="loc-share-sheet" role="dialog" aria-modal="true" aria-labelledby="loc-share-title">
            <div class="loc-share-handle" aria-hidden="true"></div>
            <div class="loc-share-head">
                <div class="loc-share-head-text">
                    <p class="loc-share-kicker">Ready to send</p>
                    <h3 id="loc-share-title">Share location</h3>
                </div>
                <button type="button" class="loc-share-close" aria-label="Close">&times;</button>
            </div>
            <div class="loc-share-card">
                <div class="loc-share-card-pin" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/>
                    </svg>
                </div>
                <div class="loc-share-card-body">
                    <p class="loc-share-preview" id="loc-share-preview"></p>
                    <div class="loc-share-url-row">
                        <input type="text" id="loc-share-url" class="form-control" readonly>
                    </div>
                </div>
            </div>
            <p class="loc-share-choose">Choose how to share</p>
            <div class="loc-share-grid">
                <button type="button" class="loc-share-opt loc-share-opt-wa" data-share-action="whatsapp">
                    <span class="loc-share-ico-wrap"><span class="loc-share-ico">WA</span></span>
                    <span>WhatsApp</span>
                </button>
                <button type="button" class="loc-share-opt" data-share-action="copy">
                    <span class="loc-share-ico-wrap"><span class="loc-share-ico">URL</span></span>
                    <span>Copy link</span>
                </button>
                <button type="button" class="loc-share-opt" data-share-action="maps">
                    <span class="loc-share-ico-wrap"><span class="loc-share-ico">Map</span></span>
                    <span>Open Maps</span>
                </button>
                <button type="button" class="loc-share-opt" data-share-action="telegram">
                    <span class="loc-share-ico-wrap"><span class="loc-share-ico">TG</span></span>
                    <span>Telegram</span>
                </button>
                <button type="button" class="loc-share-opt" data-share-action="sms">
                    <span class="loc-share-ico-wrap"><span class="loc-share-ico">SMS</span></span>
                    <span>SMS</span>
                </button>
                <button type="button" class="loc-share-opt" data-share-action="email">
                    <span class="loc-share-ico-wrap"><span class="loc-share-ico">Mail</span></span>
                    <span>Email</span>
                </button>
                <button type="button" class="loc-share-opt loc-share-opt-wide" data-share-action="native">
                    <span class="loc-share-ico-wrap"><span class="loc-share-ico">↗</span></span>
                    <span>Share to other apps</span>
                </button>
            </div>
        </div>
    `;
    document.body.appendChild(modal);

    const close = function () {
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
    };
    modal.querySelector('.loc-share-close').addEventListener('click', close);
    modal.addEventListener('click', function (e) {
        if (e.target === modal) close();
    });

    modal.querySelectorAll('[data-share-action]').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const action = btn.getAttribute('data-share-action');
            const payload = modal._payload || {};
            const url = payload.url || '';
            const text = payload.text || '';
            const title = payload.title || 'Location';

            if (action === 'copy') {
                const ok = await copyTextToClipboard(url || text);
                const prev = btn.querySelector('span:last-child');
                if (prev) {
                    const old = prev.textContent;
                    prev.textContent = ok ? 'Copied ✓' : 'Failed';
                    setTimeout(function () { prev.textContent = old; }, 1400);
                }
                return;
            }
            if (action === 'whatsapp') {
                window.open(whatsAppShareUrl(text, payload.phone), '_blank', 'noopener');
                close();
                return;
            }
            if (action === 'telegram') {
                window.open(
                    'https://t.me/share/url?url=' + encodeURIComponent(url) + '&text=' + encodeURIComponent(title + (payload.address ? ('\n' + payload.address) : '')),
                    '_blank',
                    'noopener'
                );
                close();
                return;
            }
            if (action === 'sms') {
                window.location.href = 'sms:?body=' + encodeURIComponent(text);
                close();
                return;
            }
            if (action === 'email') {
                window.location.href = 'mailto:?subject=' + encodeURIComponent(title) + '&body=' + encodeURIComponent(text);
                close();
                return;
            }
            if (action === 'maps') {
                if (url) window.open(url, '_blank', 'noopener');
                close();
                return;
            }
            if (action === 'native') {
                if (navigator.share) {
                    try {
                        await navigator.share({
                            title: title,
                            text: text,
                            url: url || undefined
                        });
                    } catch (err) {
                        if (err && err.name !== 'AbortError') {
                            console.warn(err);
                            alert('Share cancelled or not available.');
                        }
                    }
                } else {
                    // Desktop fallback: copy + open WhatsApp chooser text
                    await copyTextToClipboard(url || text);
                    alert('Link copied. Paste it in any app to share.');
                }
                close();
            }
        });
    });

    return modal;
}

/**
 * Open share sheet: Copy URL, WhatsApp, Telegram, SMS, Email, Maps, Other apps.
 * @param {{lat?:number,lng?:number,title?:string,address?:string,phone?:string,url?:string}} opts
 */
function openLocationShareSheet(opts) {
    const lat = Number(opts && opts.lat);
    const lng = Number(opts && opts.lng);
    let url = (opts && opts.url) || '';
    if (!url && Number.isFinite(lat) && Number.isFinite(lng)) {
        url = mapsLinkForCoords(lat, lng);
    }
    if (!url && !(Number.isFinite(lat) && Number.isFinite(lng))) {
        alert('Location not available yet. Take Store Front photo or Save my current location first.');
        return false;
    }

    const payload = buildLocationSharePayload(Object.assign({}, opts || {}, { url: url }));
    const modal = ensureLocationShareSheet();
    modal._payload = Object.assign({}, payload, { address: (opts && opts.address) || '' });

    const preview = modal.querySelector('#loc-share-preview');
    const urlInput = modal.querySelector('#loc-share-url');
    if (preview) preview.textContent = payload.title + (opts && opts.address ? (' · ' + opts.address) : '');
    if (urlInput) urlInput.value = payload.url || '';

    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    return true;
}

/** @deprecated alias — opens multi-platform share sheet */
function shareLocationOnWhatsApp(opts) {
    return openLocationShareSheet(opts);
}

/** Capture live GPS then open share sheet. */
async function shareCurrentLocationOnWhatsApp(extra) {
    const btn = (extra && extra.anchorEl) || document.activeElement;
    const anchor = (btn && btn.closest) ? btn : null;
    setGpsProcessLoading(true, 'Processing…', anchor);
    try {
        const allowed = typeof ensureLocationPermission === 'function'
            ? await ensureLocationPermission()
            : true;
        if (!allowed) return false;

        const pos = await getDevicePosition();
        const lat = pos.coords.latitude;
        const lng = pos.coords.longitude;
        const acc = pos.coords.accuracy;

        // Auto-fill lat/lng + address/city/PIN/zone from live GPS
        setGpsProcessLoading(true, 'Finding place…', anchor);
        if (typeof fillPlaceFromCoords === 'function') {
            await fillPlaceFromCoords(lat, lng, acc);
        } else if (typeof applyGpsToForm === 'function') {
            applyGpsToForm(lat, lng, acc, 'Current location');
        }
        window.__captureGps = { lat: lat, lng: lng, acc: acc };

        const opened = openLocationShareSheet(Object.assign({}, extra || {}, {
            lat: lat,
            lng: lng,
            title: (extra && extra.title) || 'My current location'
        }));
        setGpsProcessDone('Location recorded', anchor);
        return opened;
    } catch (err) {
        console.warn(err);
        alert(typeof geoErrorMessage === 'function' ? geoErrorMessage(err) : 'Could not get current location.');
        setGpsProcessDone('Location failed — try again', anchor);
        return false;
    }
}

/**
 * Capture live GPS and persist to stores table (profile view).
 * On add/edit forms (no store_id), only fills hidden lat/lng for save-on-submit.
 */
async function saveCurrentLocationToStore(btn) {
    const storeId = parseInt(btn.getAttribute('data-store-id') || '0', 10);
    const freezerId = parseInt(btn.getAttribute('data-freezer-id') || '0', 10);
    const csrf = btn.getAttribute('data-csrf') || '';
    const alsoShare = btn.getAttribute('data-also-share') === '1';
    const phone = btn.getAttribute('data-wa-phone') || '';
    const title = btn.getAttribute('data-wa-title') || 'Store location';

    setGpsProcessLoading(true, 'Processing…', btn);

    try {
        const allowed = typeof ensureLocationPermission === 'function'
            ? await ensureLocationPermission()
            : true;
        if (!allowed) return false;

        const pos = await getDevicePosition();
        const lat = pos.coords.latitude;
        const lng = pos.coords.longitude;
        const acc = pos.coords.accuracy;

        // Auto-fill lat/lng + address/city/state/PIN/zone/map from live GPS
        setGpsProcessLoading(true, 'Finding place…', btn);
        if (typeof fillPlaceFromCoords === 'function') {
            await fillPlaceFromCoords(lat, lng, acc);
        } else if (typeof applyGpsToForm === 'function') {
            applyGpsToForm(lat, lng, acc, 'Current location saved');
        }
        window.__captureGps = { lat: lat, lng: lng, acc: acc };

        const mapsUrl = mapsLinkForCoords(lat, lng);

        // No store yet (add form) — fields filled; saved when profile is submitted
        if (!storeId && !freezerId) {
            revealShareLocationButton(lat, lng, mapsUrl);
            setGpsProcessDone('Location recorded', btn);
            return true;
        }

        const res = await fetch('api/save_store_location.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                store_id: storeId || 0,
                freezer_id: freezerId || 0,
                latitude: lat,
                longitude: lng,
                gps_accuracy: acc,
                location_link: mapsUrl,
                csrf_token: csrf
            })
        });
        const data = await res.json().catch(function () { return {}; });
        if (!res.ok || !data.success) {
            throw new Error((data && data.error) || 'Save failed');
        }

        const savedLink = (data && data.location_link) || mapsUrl;
        revealShareLocationButton(lat, lng, savedLink);

        // Stay on page: show Share using same saved link (no second GPS fetch / no reload)
        const wrap = btn.closest('.sp-map-actions') || btn.parentElement;
        if (wrap && !wrap.querySelector('.js-share-location-btn')) {
            const shareBtn = document.createElement('button');
            shareBtn.type = 'button';
            shareBtn.className = 'btn loc-share-trigger js-share-location-btn';
            shareBtn.setAttribute('data-share-location', 'saved');
            shareBtn.setAttribute('data-wa-lat', String(lat));
            shareBtn.setAttribute('data-wa-lng', String(lng));
            shareBtn.setAttribute('data-wa-url', savedLink);
            shareBtn.setAttribute('data-wa-title', title);
            shareBtn.setAttribute('data-wa-phone', phone);
            shareBtn.innerHTML = '<svg class="loc-share-trigger-ico" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><line x1="8.59" y1="13.51" x2="15.42" y2="17.49"/><line x1="15.41" y1="6.51" x2="8.59" y2="10.49"/></svg><span>Share location</span>';
            wrap.insertBefore(shareBtn, btn);
            if (typeof window.bindShareLocationButton === 'function') {
                window.bindShareLocationButton(shareBtn);
            }
        }

        setGpsProcessDone('Location recorded', btn);
        return true;
    } catch (err) {
        console.warn(err);
        alert(err && err.message ? err.message : 'Could not save current location.');
        setGpsProcessDone('Location failed — try again', btn);
        return false;
    }
}

function bindShareLocationButton(btn) {
    if (!btn || btn.dataset.waBound === '1') return;
    btn.dataset.waBound = '1';
    btn.addEventListener('click', function (e) {
        e.preventDefault();
        const phone = btn.getAttribute('data-wa-phone') || '';
        const title = btn.getAttribute('data-wa-title') || 'Store location';
        const address = btn.getAttribute('data-wa-address') || '';
        let url = btn.getAttribute('data-wa-url') || btn.getAttribute('data-location-link') || '';
        let lat = parseFloat(btn.getAttribute('data-wa-lat') || '');
        let lng = parseFloat(btn.getAttribute('data-wa-lng') || '');

        // Always prefer already-saved form values (same session — no new GPS fetch)
        const latEl = document.getElementById('latitude');
        const lngEl = document.getElementById('longitude');
        const linkEl = document.getElementById('location_link');
        const formLat = parseFloat(latEl && latEl.value);
        const formLng = parseFloat(lngEl && lngEl.value);
        if (Number.isFinite(formLat) && Number.isFinite(formLng)) {
            lat = formLat;
            lng = formLng;
        }
        if (linkEl && linkEl.value) url = linkEl.value;
        if (!url && Number.isFinite(lat) && Number.isFinite(lng)) {
            url = mapsLinkForCoords(lat, lng);
        }

        if (!(Number.isFinite(lat) && Number.isFinite(lng)) && !url) {
            alert('Please save your current location first, then use Share location.');
            return;
        }

        openLocationShareSheet({ lat: lat, lng: lng, title: title, address: address, phone: phone, url: url });
    });
}

function initLocationShare() {
    document.querySelectorAll('[data-wa-share-location], [data-share-location]').forEach(bindShareLocationButton);
    window.bindShareLocationButton = bindShareLocationButton;

    // If form already has saved GPS (edit / after reload), show Share
    if (hasSavedLocationOnForm()) {
        const latEl = document.getElementById('latitude');
        const lngEl = document.getElementById('longitude');
        const linkEl = document.getElementById('location_link');
        revealShareLocationButton(
            parseFloat(latEl && latEl.value),
            parseFloat(lngEl && lngEl.value),
            (linkEl && linkEl.value) || ''
        );
    }

    document.querySelectorAll('[data-save-current-location]').forEach(function (btn) {
        if (btn.dataset.saveLocBound === '1') return;
        btn.dataset.saveLocBound = '1';
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            saveCurrentLocationToStore(btn);
        });
    });

    document.querySelectorAll('[data-copy], #btn-copy-location-link').forEach(function (btn) {
        if (btn.dataset.copyBound === '1') return;
        btn.dataset.copyBound = '1';
        btn.addEventListener('click', async function (e) {
            e.preventDefault();
            const text = btn.getAttribute('data-copy') || btn.dataset.copy || '';
            if (!text) return;
            const ok = await copyTextToClipboard(text);
            const prev = btn.textContent;
            btn.textContent = ok ? 'Copied ✓' : 'Copy failed';
            setTimeout(function () { btn.textContent = prev; }, 1400);
        });
    });
}

window.shareLocationOnWhatsApp = shareLocationOnWhatsApp;
window.openLocationShareSheet = openLocationShareSheet;
window.shareCurrentLocationOnWhatsApp = shareCurrentLocationOnWhatsApp;
window.saveCurrentLocationToStore = saveCurrentLocationToStore;
window.revealShareLocationButton = revealShareLocationButton;
window.setGpsProcessDone = setGpsProcessDone;
