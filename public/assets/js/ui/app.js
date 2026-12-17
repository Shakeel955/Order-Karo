/*
 * Shared front-end helpers used by every screen.
 * All HTML built in JavaScript goes through esc(): user data can never inject markup (NFR-06).
 */
(function () {
    // Installed app: remember it (cookie) so every page uses the app look, even without ?source=app.
    try {
        var root = document.documentElement;
        var fromUrl = /[?&]source=app\b/.test(location.search);
        var standalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches;
        if (fromUrl || standalone) {
            document.cookie = 'ok_surface=app; path=/; max-age=31536000; samesite=lax';
            root.classList.remove('surface-web'); root.classList.add('surface-app');
        } else if (/[?&]surface=web\b/.test(location.search)) {
            document.cookie = 'ok_surface=; path=/; max-age=0';
        }
    } catch (e) { /* surface detection is optional */ }

    'use strict';

    const CSRF = document.querySelector('meta[name="csrf-token"]');
    const BASE = (document.body.dataset && document.body.dataset.base) || '';

    /** Escapes a value for HTML. Every dynamic value goes through this. */
    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /** App URL builder: url('menu') matches the PHP url() helper. */
    function url(path) {
        const clean = String(path || '').replace(/^\/+/, '');
        const base = document.documentElement.getAttribute('data-base') || '';
        return base + '/' + clean;
    }

    /** fetch wrapper: JSON in, JSON out, CSRF header, one toast on failure. */
    async function api(path, options = {}) {
        const opts = {
            method: options.method || 'GET',
            headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' },
        };
        if (options.method && options.method !== 'GET') {
            opts.headers['X-CSRF-Token'] = CSRF ? CSRF.getAttribute('content') : '';
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(options.data || {});
        }
        const response = await fetch(url(path), opts);
        let data = {};
        try { data = await response.json(); } catch (e) { /* empty body */ }
        if (!response.ok) {
            const message = (data.error && data.error.message) || 'Something went wrong. Please try again.';
            if (!options.silent) toast(message, 'error');
            const error = new Error(message);
            error.fields = data.error && data.error.fields;
            error.status = response.status;
            throw error;
        }
        return data;
    }

    /** Posts a normal form with fetch, then reloads or redirects as told. */
    async function submitForm(form) {
        const action = form.getAttribute('action') || window.location.pathname;
        const body = new URLSearchParams(new FormData(form));
        const response = await fetch(action, {
            method: 'POST',
            headers: { 'X-Requested-With': 'fetch', 'X-CSRF-Token': CSRF ? CSRF.getAttribute('content') : '' },
            body,
        });
        let data = {};
        try { data = await response.json(); } catch (e) { /* no body */ }
        if (!response.ok) {
            toast((data.error && data.error.message) || 'Something went wrong.', 'error');
            return null;
        }
        return data;
    }

    /** A short message near the top of the screen. */
    function toast(message, type = 'success') {
        let host = document.getElementById('toast-host');
        if (!host) {
            host = document.createElement('div');
            host.id = 'toast-host';
            host.style.cssText = 'position:fixed;top:16px;left:50%;transform:translateX(-50%);z-index:100;display:flex;flex-direction:column;gap:8px;max-width:min(480px,90vw);';
            document.body.appendChild(host);
        }
        const el = document.createElement('div');
        el.className = 'toast toast--' + type;
        el.setAttribute('role', 'status');
        el.textContent = message;
        host.appendChild(el);
        setTimeout(() => { el.remove(); }, 5000);
    }

    /** Confirms a destructive action with a dialog. */
    function confirmDialog(message, confirmLabel = 'Yes, continue') {
        return window.confirm(message + '\n\n' + confirmLabel + '?');
    }

    /** GET /api/live once: events since a cursor, delivered to a callback. */
    function createPoller(since, onEvents, intervalMs = 10000) {
        let cursor = since || 0;
        let stopped = false;
        async function tick() {
            if (stopped) return;
            try {
                const data = await api('/api/live?since=' + cursor, { silent: true });
                setConnection(true);
                cursor = data.cursor;
                if (data.events && data.events.length) onEvents(data.events);
            } catch (e) { setConnection(false); /* transient; the next tick retries */ }
            if (!stopped) setTimeout(tick, intervalMs);
        }
        setTimeout(tick, intervalMs);
        return { stop() { stopped = true; } };
    }

    // The base path is stamped on <html> by the layout for JS url().
    if (!document.documentElement.getAttribute('data-base')) {
        const match = window.location.pathname.match(/^(\/[^/]+)\//);
        if (window.location.pathname.startsWith('/order-karo')) document.documentElement.setAttribute('data-base', '/order-karo');
    }

    /*
     * Live screens declare data-live-reload and data-interval (ms). We poll the
     * event feed and reload when something changed, but never while the person
     * is typing in a field — the reload waits until they finish.
     */
    document.querySelectorAll('[data-live-reload]').forEach((el) => {
        const interval = parseInt(el.dataset.interval || '10000', 10);
        let cursor = null;
        let pendingReload = false;
        function typing() {
            const active = document.activeElement;
            return active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)
                && active.type !== 'checkbox' && active.type !== 'radio';
        }
        async function tick() {
            try {
                const data = await api('/api/live?since=' + (cursor === null ? 0 : cursor), { silent: true });
                setConnection(true);
                if (cursor === null) {
                    cursor = data.cursor; // first poll only sets the starting point
                } else if (data.events && data.events.length) {
                    cursor = data.cursor;
                    if (typing()) pendingReload = true;
                    else window.location.reload();
                }
            } catch (e) { setConnection(false); /* transient; next tick retries */ }
            if (pendingReload && !typing()) { window.location.reload(); return; }
            setTimeout(tick, interval);
        }
        setTimeout(tick, Math.min(interval, 2000));
    });

    /** Connection indicator shared by staff screens (#connection). */
    function setConnection(online) {
        const indicator = document.getElementById('connection');
        if (!indicator) return;
        indicator.dataset.state = online ? 'on' : 'off';
        const label = indicator.querySelector('span');
        if (label) label.textContent = online ? 'Connected' : 'Reconnecting…';
    }
    window.addEventListener('online', () => setConnection(true));
    window.addEventListener('offline', () => setConnection(false));
    if (!navigator.onLine) setConnection(false);

    /*
     * Sound with a persisted mute (localStorage ok-sound-muted). Browsers may
     * block audio before a tap; callers also show a visual alert.
     */
    const sound = {
        muted() { try { return localStorage.getItem('ok-sound-muted') === '1'; } catch (e) { return false; } },
        setMuted(muted) {
            try { localStorage.setItem('ok-sound-muted', muted ? '1' : '0'); } catch (e) { /* ignore */ }
            document.querySelectorAll('#sound-toggle').forEach((btn) => {
                btn.textContent = muted ? 'Sound: off' : 'Sound: on';
                btn.setAttribute('aria-pressed', muted ? 'true' : 'false');
            });
        },
        beep(kind) {
            if (sound.muted()) return false;
            try {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                if (!Ctx) return false;
                const ctx = new Ctx();
                if (ctx.state === 'suspended') { ctx.resume(); }
                const notes = kind === 'call' ? [880, 880] : [660, 880];
                notes.forEach((freq, i) => {
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.frequency.value = freq;
                    osc.connect(gain); gain.connect(ctx.destination);
                    const start = ctx.currentTime + i * 0.22;
                    gain.gain.setValueAtTime(0.18, start);
                    gain.gain.exponentialRampToValueAtTime(0.001, start + 0.2);
                    osc.start(start); osc.stop(start + 0.22);
                });
                return true;
            } catch (e) { return false; }
        },
    };
    document.querySelectorAll('#sound-toggle').forEach((btn) => {
        btn.addEventListener('click', () => {
            const next = !sound.muted();
            sound.setMuted(next);
            if (!next) sound.beep('ready');
        });
    });
    sound.setMuted(sound.muted());

    // OTP expiry and resend timers shared by signup, password reset and mobile change.
    function formatOtpTime(seconds) {
        seconds = Math.max(0, seconds);
        const minutes = Math.floor(seconds / 60);
        const remainder = seconds % 60;
        return minutes + ':' + String(remainder).padStart(2, '0');
    }
    document.querySelectorAll('.otp-expiry:not([id])').forEach((expiry) => {
        const count = expiry.querySelector('.otp-expiry-count');
        let left = parseInt(expiry.dataset.seconds || '0', 10);
        if (!count || left <= 0) return;
        count.textContent = formatOtpTime(left);
        const timer = setInterval(() => {
            left -= 1;
            if (left <= 0) {
                clearInterval(timer);
                count.textContent = '0:00';
                expiry.classList.add('otp-expired');
                const label = expiry.querySelector('span');
                if (label) label.textContent = 'Code expired. Request a new code.';
            } else {
                count.textContent = formatOtpTime(left);
            }
        }, 1000);
    });
    document.querySelectorAll('.otp-resend-btn').forEach((button) => {
        const status = button.parentElement?.querySelector('.otp-resend-status');
        let left = parseInt(button.dataset.wait || '0', 10);
        if (!status) return;
        if (left <= 0) {
            button.disabled = false;
            return;
        }
        const timer = setInterval(() => {
            left -= 1;
            if (left <= 0) {
                clearInterval(timer);
                button.disabled = false;
                status.textContent = status.dataset.readyText || "Didn't get it? Resend now.";
            } else {
                const count = status.querySelector('.otp-resend-count');
                if (count) count.textContent = String(left);
            }
        }, 1000);
    });

    // Inline handlers are not allowed by the Content-Security-Policy: forms and buttons declare intent with data attributes.
    document.addEventListener('submit', (event) => {
        const message = event.target && event.target.getAttribute ? event.target.getAttribute('data-confirm') : null;
        if (message && confirmDialog(message) === false) event.preventDefault();
    }, true);
    document.addEventListener('click', (event) => {
        if (event.target.closest && event.target.closest('[data-print]')) window.print();
    });

    // Show / hide password.
    document.addEventListener('click', (event) => {
        const btn = event.target.closest && event.target.closest('[data-toggle-password]');
        if (!btn) return;
        const input = document.getElementById(btn.dataset.togglePassword);
        if (!input) return;
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.textContent = show ? (btn.dataset.hideText || 'Hide') : (btn.dataset.showText || 'Show');
        btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    });

    // Installable app: service worker, Chrome install button, and the dismissible Get-the-app banner.
    (function () {
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => { navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {}); });
        }
        const standalone = window.matchMedia && window.matchMedia('(display-mode: standalone)').matches;
        const KEY = 'ok-get-app-dismissed';
        let dismissedAt = 0;
        try { dismissedAt = parseInt(localStorage.getItem(KEY) || '0', 10); } catch (e) { /* ignore */ }
        const recentlyDismissed = Date.now() - dismissedAt < 7 * 24 * 3600 * 1000;
        document.querySelectorAll('[data-get-app]').forEach((box) => {
            if (standalone) { box.hidden = true; return; }
            if (box.dataset.getApp === 'banner' && !recentlyDismissed) box.hidden = false;
        });
        document.addEventListener('click', (event) => {
            if (event.target.closest && event.target.closest('[data-get-app-dismiss]')) {
                try { localStorage.setItem(KEY, String(Date.now())); } catch (e) { /* ignore */ }
                document.querySelectorAll('[data-get-app=banner]').forEach((b) => { b.hidden = true; });
            }
        });
        let deferred = null;
        window.addEventListener('beforeinstallprompt', (event) => {
            event.preventDefault();
            deferred = event;
            document.querySelectorAll('[data-install]').forEach((b) => { b.hidden = false; });
        });
        document.addEventListener('click', (event) => {
            if (!deferred || !event.target.closest || !event.target.closest('[data-install]')) return;
            deferred.prompt();
            deferred.userChoice.finally(() => { deferred = null; document.querySelectorAll('[data-install]').forEach((b) => { b.hidden = true; }); });
        });
    })();

    // Update notice inside the installed app: the APK is built with start URL /?source=app&av=<version>.
    (function () {
        const notice = document.querySelector("[data-update-notice]");
        const standalone = window.matchMedia && window.matchMedia("(display-mode: standalone)").matches;
        if (!notice || !standalone) return;
        let installed = "";
        try {
            const fromUrl = new URLSearchParams(location.search).get("av");
            if (fromUrl) localStorage.setItem("ok-app-version", fromUrl);
            installed = localStorage.getItem("ok-app-version") || "";
        } catch (e) { /* ignore */ }
        const parts = (v) => v.split(".").map((n) => parseInt(n, 10) || 0);
        const older = (a, b) => { const x = parts(a), y = parts(b); for (let i = 0; i < 3; i++) { if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) < (y[i] || 0); } return false; };
        if (installed && older(installed, notice.dataset.latest)) notice.hidden = false;
    })();

    // Phone alerts (Web Push): Turn on / Turn off on the Profile page.
    (function () {
        const card = document.querySelector("[data-push-card]");
        if (!card || !("serviceWorker" in navigator) || !("PushManager" in window) || !("Notification" in window)) return;
        const on = card.querySelector("[data-push-on]"), off = card.querySelector("[data-push-off]"), status = card.querySelector("[data-push-status]");
        const toKey = (b64) => { const pad = "=".repeat((4 - b64.length % 4) % 4); const raw = atob((b64 + pad).replace(/-/g, "+").replace(/_/g, "/")); return Uint8Array.from(raw, (c) => c.charCodeAt(0)); };
        const refresh = (sub) => { on.hidden = !!sub; off.hidden = !sub; if (sub && status) status.textContent = status.dataset.onText || "On for this phone."; };
        card.hidden = false;
        navigator.serviceWorker.ready.then((reg) => reg.pushManager.getSubscription()).then(refresh).catch(() => {});
        on.addEventListener("click", async () => {
            try {
                if ((await Notification.requestPermission()) !== "granted") { toast("Notifications are blocked in your browser settings.", "error"); return; }
                // Never wait forever: if the worker cannot start, say so instead of leaving the button silent.
                const reg = await Promise.race([navigator.serviceWorker.ready, new Promise((_, no) => setTimeout(() => no(new Error('worker')), 10000))]);
                const sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: toKey(card.dataset.pushKey) });
                await api("/push/subscribe", { method: "POST", data: { subscription: sub.toJSON() } });
                refresh(sub); toast("Order ready alerts are on.");
            } catch (e) { toast("Could not turn on alerts on this device.", "error"); }
        });
        off.addEventListener("click", async () => {
            try {
                const reg = await navigator.serviceWorker.ready;
                const sub = await reg.pushManager.getSubscription();
                if (sub) { await api("/push/unsubscribe", { method: "POST", data: { endpoint: sub.endpoint } }); await sub.unsubscribe(); }
                refresh(null); if (status) status.textContent = status.dataset.offText || "Alerts are off.";
            } catch (e) { /* ignore */ }
        });
    })();

    window.OK = { esc, url, api, toast, confirmDialog, createPoller, submitForm, setConnection, sound };
})();
