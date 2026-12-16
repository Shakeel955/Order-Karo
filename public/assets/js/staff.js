/* Staff screens: connection indicator, Ready alert, per-screen polling hooks. */
(function () {
    'use strict';
    if (!window.OK) return;

    const indicator = document.getElementById('connection');
    if (indicator) {
        async function health() {
            try {
                const data = await OK.api('/health', { silent: true });
                OK.setConnection(!!data.ok);
            } catch (e) {
                OK.setConnection(false);
            }
        }
        setInterval(health, 10000);
        window.addEventListener('online', health);
    }

    /*
     * Counter Ready alert: poll the live feed, beep once per order that
     * becomes Ready, and show a visual alert (audio may be blocked or
     * muted). Seen order ids persist in localStorage so a reload does not
     * beep again for the same order.
     */
    const isCounter = window.location.pathname.includes('/counter') || window.location.pathname.includes('/admin/payments');
    if (isCounter) {
        const SEEN_KEY = 'ok-ready-seen';
        function seenIds() {
            try { return JSON.parse(localStorage.getItem(SEEN_KEY) || '[]'); } catch (e) { return []; }
        }
        function remember(id) {
            const ids = seenIds();
            if (!ids.includes(id)) {
                ids.push(id);
                try { localStorage.setItem(SEEN_KEY, JSON.stringify(ids.slice(-100))); } catch (e) { /* ignore */ }
            }
        }
        function visualAlert(event, text) {
            let host = document.getElementById('staff-alerts');
            if (!host) {
                host = document.createElement('div');
                host.id = 'staff-alerts';
                const main = document.querySelector('main') || document.body;
                main.insertBefore(host, main.firstChild);
            }
            const number = (event.payload && event.payload.number) || ('#' + ((event.payload && event.payload.order_id) || ''));
            const el = document.createElement('p');
            el.className = 'banner ' + (text ? 'banner--warning' : 'banner--success') + ' ready-alert';
            el.setAttribute('role', 'alert');
            el.innerHTML = text
                ? '<span><strong>Payment to verify: order ' + OK.esc(number) + '</strong> — ' + OK.esc(text) + '</span>'
                : '<span><strong>Order ' + OK.esc(number) + ' is Ready</strong> — hand it over at the counter.</span>';
            host.appendChild(el);
            setTimeout(() => { el.remove(); }, 30000);
        }
        let cursor = null;
        async function pollReady() {
            try {
                const data = await OK.api('/api/live?since=' + (cursor === null ? 0 : cursor), { silent: true });
                OK.setConnection(true);
                if (cursor === null) {
                    // First poll only sets the starting point: orders already
                    // Ready do not beep.
                    cursor = data.cursor;
                } else {
                    cursor = data.cursor;
                    (data.events || []).forEach((event) => {
                        if (event.type === 'payment.submitted') {
                            const pid = 'pay-' + ((event.payload && event.payload.payment_id) || event.id);
                            if (seenIds().includes(pid)) return;
                            remember(pid);
                            OK.sound.beep('call');
                            visualAlert(event, 'check the payment in the queue below.');
                            return;
                        }
                        if (event.type !== 'order.ready') return;
                        const id = String((event.payload && event.payload.order_id) || event.id);
                        if (seenIds().includes(id)) return;
                        remember(id);
                        OK.sound.beep('ready');
                        visualAlert(event);
                    });
                }
            } catch (e) {
                OK.setConnection(false);
            }
            setTimeout(pollReady, 5000);
        }
        setTimeout(pollReady, 1500);
    }

    // Screens declare what to refresh: data-refresh="/api/…" and a render function on window.
    document.querySelectorAll('[data-refresh]').forEach((el) => {
        const endpoint = el.dataset.refresh;
        const interval = parseInt(el.dataset.interval || '10000', 10);
        const render = window[el.dataset.render || 'renderScreen'];
        if (typeof render !== 'function') return;
        async function tick() {
            try {
                const data = await OK.api(endpoint, { silent: true });
                OK.setConnection(true);
                render(data);
            } catch (e) { OK.setConnection(false); /* retry next tick */ }
            setTimeout(tick, interval);
        }
        setTimeout(tick, interval);
    });
})();
