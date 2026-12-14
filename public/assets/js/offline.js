/* Offline counter: cached menu + queued cash orders in localStorage.
   Orders sync in the order taken to /api/counter/offline/sync; the kitchen
   only sees an order after a successful sync. */
(function () {
    'use strict';
    var app = document.getElementById('offline-app');
    if (!app || !window.OK) return;

    var MENU_KEY = 'ok-offline-menu';
    var QUEUE_KEY = 'ok-offline-queue';
    var DEVICE_KEY = 'ok-offline-device-id';
    var SEQ_KEY = 'ok-offline-seq';

    function readJson(key, fallback) {
        try {
            var value = JSON.parse(localStorage.getItem(key) || 'null');
            return value === null ? fallback : value;
        } catch (e) { return fallback; }
    }
    function writeJson(key, value) {
        try { localStorage.setItem(key, JSON.stringify(value)); } catch (e) { /* storage full/blocked */ }
    }
    function deviceId() {
        var id = localStorage.getItem(DEVICE_KEY);
        if (!id) {
            id = 'dev-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
            try { localStorage.setItem(DEVICE_KEY, id); } catch (e) { /* keep in-memory id */ }
        }
        return id;
    }
    function fmt(paisa) {
        return 'Rs ' + (paisa / 100).toLocaleString('en-PK', { maximumFractionDigits: paisa % 100 ? 2 : 0 });
    }

    // Menu: embedded copy is the freshest; cache it for later offline visits.
    var embedded = [];
    try { embedded = JSON.parse(app.dataset.menu || '[]'); } catch (e) { embedded = []; }
    var menu = embedded.length ? embedded : readJson(MENU_KEY, []);
    if (embedded.length) writeJson(MENU_KEY, embedded);
    document.getElementById('offline-device').textContent = deviceId();
    document.getElementById('offline-menu-note').textContent = embedded.length
        ? 'Menu cached on this device just now (' + embedded.length + ' items).'
        : 'Showing the menu cached on this device (' + menu.length + ' items). Prices are the prices when it was cached.';

    var lines = []; // {menu_item_id, option_ids, quantity, label, unit_paisa}
    var byId = {};
    menu.forEach(function (item) { byId[item.id] = item; });

    function renderMenu(filter) {
        var box = document.getElementById('offline-menu');
        var q = (filter || '').trim().toLowerCase();
        var shown = menu.filter(function (item) {
            return !q || item.name.toLowerCase().includes(q) || (item.category_name || '').toLowerCase().includes(q);
        });
        if (!shown.length) {
            box.innerHTML = '<p class="muted">No cached items match.</p>';
            return;
        }
        box.innerHTML = shown.map(function (item) {
            var options = (item.option_groups || []).map(function (group) {
                var rows = (group.options || []).map(function (option) {
                    var type = group.selection === 'single' ? 'radio' : 'checkbox';
                    return '<label class="option-row"><input type="' + type + '" name="opt-' + item.id +
                        '" value="' + Number(option.id) + '" data-price="' + Number(option.price_add_on_paisa || 0) +
                        '" data-label="' + OK.esc(group.name + ': ' + option.name) + '"><span>' + OK.esc(option.name) +
                        '</span><span class="muted">' + (Number(option.price_add_on_paisa) > 0 ? '+' + fmt(Number(option.price_add_on_paisa)) : 'Included') + '</span></label>';
                }).join('');
                return '<fieldset class="option-group"><legend>' + OK.esc(group.name) +
                    (Number(group.is_required) === 1 ? ' (required)' : '') + '</legend>' + rows + '</fieldset>';
            }).join('');
            return '<article class="menu-card' + (item.sold_out ? ' is-sold-out' : '') + '">' +
                '<div class="menu-card-body"><h3>' + OK.esc(item.name) + '</h3>' +
                '<p class="muted">' + fmt(item.price_paisa) + ' · ' + OK.esc(item.category_name || '') + '</p>' +
                (item.sold_out
                    ? '<span class="badge badge--terracotta">Sold out when cached</span>'
                    : options + '<button type="button" class="btn btn--primary btn--small" data-offline-add="' + item.id + '">Add</button>') +
                '</div></article>';
        }).join('');
        box.querySelectorAll('[data-offline-add]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var item = byId[btn.dataset.offlineAdd];
                if (!item) return;
                var card = btn.closest('.menu-card');
                var checked = Array.from(card.querySelectorAll('input[name="opt-' + item.id + '"]:checked'));
                var requiredGroups = (item.option_groups || []).filter(function (g) { return Number(g.is_required) === 1; });
                for (var i = 0; i < requiredGroups.length; i++) {
                    var group = requiredGroups[i];
                    var picked = checked.some(function (el) {
                        return (group.options || []).some(function (o) { return Number(o.id) === Number(el.value); });
                    });
                    if (!picked) {
                        document.getElementById('offline-error').textContent = 'Choose an option for ' + group.name + ' first.';
                        return;
                    }
                }
                document.getElementById('offline-error').textContent = '';
                var optionIds = checked.map(function (el) { return Number(el.value); });
                var unit = item.price_paisa + checked.reduce(function (sum, el) { return sum + Number(el.dataset.price || 0); }, 0);
                var labels = checked.map(function (el) { return el.dataset.label; });
                var key = item.id + '|' + optionIds.slice().sort().join(',');
                var existing = lines.find(function (l) { return l.key === key; });
                if (existing) existing.quantity++;
                else lines.push({
                    key: key, menu_item_id: item.id, option_ids: optionIds, quantity: 1,
                    label: item.name + (labels.length ? ' (' + labels.join(', ') + ')' : ''),
                    unit_paisa: unit
                });
                renderLines();
            });
        });
    }

    function totalPaisa() {
        return lines.reduce(function (sum, l) { return sum + l.unit_paisa * l.quantity; }, 0);
    }
    function renderLines() {
        var box = document.getElementById('offline-lines');
        if (!lines.length) box.innerHTML = '<p class="muted">Nothing added yet. Tap an item to add one.</p>';
        else {
            box.innerHTML = lines.map(function (line, i) {
                return '<div class="row-between builder-line"><span>' + line.quantity + ' × ' + OK.esc(line.label) + '</span>' +
                    '<span>' + fmt(line.unit_paisa * line.quantity) +
                    ' <button type="button" class="linklike" data-dec="' + i + '" aria-label="One less">−</button>' +
                    ' <button type="button" class="linklike" data-inc="' + i + '" aria-label="One more">+</button>' +
                    ' <button type="button" class="linklike linklike--danger" data-remove="' + i + '">Remove</button></span></div>';
            }).join('');
        }
        document.getElementById('offline-total').textContent = fmt(totalPaisa());
        updateChange();
        box.querySelectorAll('[data-inc]').forEach(function (b) { b.onclick = function () { lines[b.dataset.inc].quantity++; renderLines(); }; });
        box.querySelectorAll('[data-dec]').forEach(function (b) {
            b.onclick = function () {
                var l = lines[b.dataset.dec];
                l.quantity--;
                if (l.quantity < 1) lines.splice(b.dataset.dec, 1);
                renderLines();
            };
        });
        box.querySelectorAll('[data-remove]').forEach(function (b) { b.onclick = function () { lines.splice(b.dataset.remove, 1); renderLines(); }; });
    }
    function updateChange() {
        var input = document.getElementById('offline-received');
        var out = document.getElementById('offline-change');
        var received = Math.round((parseFloat(input.value) || 0) * 100);
        if (!input.value) { out.textContent = ''; return; }
        var change = received - totalPaisa();
        out.textContent = change >= 0 ? 'Change due: ' + fmt(change) : 'Not enough: ' + fmt(-change) + ' more needed.';
    }
    document.getElementById('offline-received').addEventListener('input', updateChange);
    document.getElementById('offline-q').addEventListener('input', function (e) { renderMenu(e.target.value); });
    document.getElementById('offline-search-form').addEventListener('submit', function (e) { e.preventDefault(); });

    function queue() { return readJson(QUEUE_KEY, []); }
    function saveQueue(items) { writeJson(QUEUE_KEY, items); renderQueue(); }
    function renderQueue() {
        var items = queue();
        document.getElementById('offline-queue-count').textContent = String(items.length);
        var box = document.getElementById('offline-queue');
        if (!items.length) {
            box.innerHTML = '<p class="muted">No queued orders. Synced orders appear here with their final numbers.</p>';
            return;
        }
        box.innerHTML = items.map(function (order, i) {
            var summary = order.lines.map(function (l) { return l.quantity + ' × ' + l.label; }).join(', ');
            return '<div class="offline-queued">' +
                '<div class="row-between"><strong>' + OK.esc(order.provisional_number) + '</strong>' +
                '<strong>' + fmt(order.total_paisa) + '</strong></div>' +
                '<p class="muted">' + OK.esc(summary) + '</p>' +
                '<p class="muted">' + OK.esc(order.customer_name || 'Walk-in') +
                (order.table_number ? ' · Table ' + OK.esc(order.table_number) : ' · Counter') +
                ' · Cash ' + fmt(order.amount_received_paisa) +
                ' · ' + OK.esc(new Date(order.sold_at).toLocaleTimeString()) + '</p>' +
                '<button type="button" class="linklike linklike--danger" data-drop="' + i + '">Remove from queue</button>' +
                '</div>';
        }).join('');
        box.querySelectorAll('[data-drop]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!window.confirm('Remove this queued order? It was never sent to the kitchen.')) return;
                var itemsNow = queue();
                itemsNow.splice(Number(btn.dataset.drop), 1);
                saveQueue(itemsNow);
            });
        });
    }

    document.getElementById('offline-form').addEventListener('submit', function (event) {
        event.preventDefault();
        var error = document.getElementById('offline-error');
        error.textContent = '';
        if (!lines.length) { error.textContent = 'Add at least one item first.'; return; }
        var received = Math.round((parseFloat(document.getElementById('offline-received').value) || 0) * 100);
        if (received < totalPaisa()) { error.textContent = 'Cash received is less than the total.'; return; }
        var seq = Number(localStorage.getItem(SEQ_KEY) || '0') + 1;
        try { localStorage.setItem(SEQ_KEY, String(seq)); } catch (e) { /* seq still used below */ }
        var provisional = 'OFF-' + String(seq).padStart(3, '0');
        var order = {
            client_order_id: deviceId() + '-' + Date.now().toString(36) + '-' + seq,
            provisional_number: provisional,
            device_id: deviceId(),
            sold_at: new Date().toISOString(),
            customer_name: document.getElementById('offline-customer').value.trim() || null,
            student_id: document.getElementById('offline-student').value.trim() || null,
            table_number: document.getElementById('offline-table').value || null,
            note: document.getElementById('offline-note').value.trim() || null,
            shift_id: app.dataset.shiftId ? Number(app.dataset.shiftId) : null,
            amount_received_paisa: received,
            total_paisa: totalPaisa(),
            lines: lines.map(function (l) {
                return {
                    menu_item_id: l.menu_item_id, option_ids: l.option_ids,
                    quantity: l.quantity, unit_paisa: l.unit_paisa, label: l.label, note: null
                };
            })
        };
        var items = queue();
        items.push(order);
        saveQueue(items);
        lines = [];
        event.target.reset();
        renderLines();
        OK.toast('Queued as ' + provisional + '. The kitchen sees it only after sync.');
        if (navigator.onLine) syncQueue();
    });

    var syncing = false;
    function syncQueue() {
        var items = queue();
        var resultsBox = document.getElementById('offline-results');
        if (syncing || !items.length) {
            if (!items.length) resultsBox.innerHTML = '<p class="muted">Nothing to sync.</p>';
            return;
        }
        syncing = true;
        var btn = document.getElementById('offline-sync-btn');
        btn.disabled = true;
        btn.textContent = 'Syncing…';
        OK.api('/api/counter/offline/sync', {
            method: 'POST',
            silent: true,
            data: { device_id: deviceId(), orders: items }
        }).then(function (data) {
            var results = data.results || [];
            var byClient = {};
            results.forEach(function (r) { byClient[r.client_order_id] = r; });
            var remaining = items.filter(function (order) {
                var r = byClient[order.client_order_id];
                return !r || r.status === 'failed';
            });
            saveQueue(remaining);
            resultsBox.innerHTML = '<h3>Sync results</h3>' + results.map(function (r) {
                if (r.status === 'failed') {
                    return '<p class="banner banner--warning">' + OK.esc(r.provisional_number || '') +
                        ' failed: ' + OK.esc(r.error || 'unknown error') + ' It stays in the queue.</p>';
                }
                return '<p class="banner banner--success">' + OK.esc(r.provisional_number || '') +
                    ' → final number <strong>' + OK.esc(r.order_number || '') + '</strong>' +
                    (r.status === 'duplicate' ? ' (already synced)' : '') +
                    (r.stock_problem ? ' · Stock problem flagged for the kitchen' : '') + '</p>';
            }).join('');
        }).catch(function (err) {
            resultsBox.innerHTML = '<p class="banner banner--warning">Sync failed: ' + OK.esc(err.message) +
                ' Orders stay queued on this device.</p>';
        }).finally(function () {
            syncing = false;
            btn.disabled = false;
            btn.textContent = 'Sync now';
        });
    }
    document.getElementById('offline-sync-btn').addEventListener('click', syncQueue);

    function connection() {
        var el = document.getElementById('offline-connection');
        el.textContent = navigator.onLine
            ? 'Online — queued orders can sync.'
            : 'Offline — orders queue on this device.';
    }
    window.addEventListener('online', function () { connection(); syncQueue(); });
    window.addEventListener('offline', connection);
    connection();
    renderMenu('');
    renderLines();
    renderQueue();
    if (navigator.onLine && queue().length) syncQueue();
})();
