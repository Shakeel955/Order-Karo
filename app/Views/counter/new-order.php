<?php
/** Walk-in order builder: menu + Quick Add shelf + barcode, then cash in one step. */
$catalog = $catalog ?? [];
$shelf = $shelf ?? [];
$tables = $tables ?? [];
$combos = $combos ?? [];
$shift = $shift ?? null;
$hasPin = !empty($hasPin);
$pinWindowValid = !empty($pinWindowValid);
$studentDiscountPct = (int) ($studentDiscountPct ?? 0);
$taxRateBp = (int) ($taxRateBp ?? 0);
$pricesIncludeTax = !empty($pricesIncludeTax);
?>
<?php if ($shift === null): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span><strong>No open shift.</strong> You can create orders, but cash can only be taken during an open shift.
        <a href="<?= e(url('/counter/shift')) ?>">Open shift</a></span></p>
<?php endif; ?>
<?php if (!$hasPin): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span><strong>Set your PIN</strong> before taking cash. <a href="<?= e(url('/counter/shift')) ?>">Set PIN</a></span></p>
<?php endif; ?>
<div class="counter-builder">
    <section class="stack">
        <form class="search-form" id="barcode-form">
            <label for="barcode">Barcode</label>
            <input id="barcode" name="barcode" placeholder="Scan or type a barcode, then Enter" autocomplete="off">
            <button class="btn btn--secondary btn--small">Find</button>
            <button type="button" class="btn btn--secondary btn--small" id="scan-camera" hidden>Scan with camera</button>
        </form>
        <div id="scan-box" hidden>
            <video id="scan-video" playsinline muted style="width:100%;max-width:360px;border-radius:12px"></video>
            <button type="button" class="btn btn--ghost btn--small" id="scan-stop">Stop scanning</button>
        </div>
        <p class="field-error" id="barcode-error" role="alert"></p>

        <h2 class="section-title">Quick Add — counter shelf</h2>
        <div class="quick-add">
            <?php foreach ($shelf as $item): ?>
                <button type="button" class="quick-add-btn" data-add-item="<?= e($item['id']) ?>" <?= $item['sold_out'] ? 'disabled' : '' ?>>
                    <strong><?= e($item['name']) ?></strong>
                    <span><?= e(money($item['price_paisa'])) ?><?= $item['sold_out'] ? ' · Sold out' : '' ?></span>
                </button>
            <?php endforeach; ?>
            <?php if ($shelf === []): ?><p class="muted">No shelf items yet. The Admin adds them in Menu and master data.</p><?php endif; ?>
        </div>

        <?php if ($combos !== []): ?>
            <h2 class="section-title">Combos</h2>
            <div class="menu-grid">
                <?php foreach ($combos as $combo): ?>
                    <article class="menu-card" data-item-name="<?= e(mb_strtolower($combo['name'])) ?>">
                        <div class="menu-card-body">
                            <h3><?= e($combo['name']) ?></h3>
                            <p class="muted"><?= e(money($combo['price_paisa'])) ?> · Combo</p>
                            <form class="stack-small combo-form" data-combo-id="<?= e($combo['id']) ?>"
                                  data-combo-name="<?= e($combo['name']) ?>" data-combo-price="<?= e($combo['price_paisa']) ?>">
                                <?php foreach ($combo['components'] as $component): ?>
                                    <?php if (!empty($component['menu_item_id'])): ?>
                                        <p class="muted"><?= e($component['quantity']) ?> × <?= e($component['item_name']) ?></p>
                                    <?php else: ?>
                                        <?php $needed = max(1, (int) $component['choice_count']); ?>
                                        <fieldset class="option-group">
                                            <legend>Choose <?= e($needed) ?> · <?= e($component['category_name']) ?></legend>
                                            <?php foreach ($component['choice_items'] ?? [] as $choice): ?>
                                                <label class="option-row<?= !empty($choice['sold_out']) ? ' is-disabled' : '' ?>">
                                                    <input type="<?= $needed === 1 ? 'radio' : 'checkbox' ?>"
                                                           name="choice-<?= e($component['category_id']) ?>"
                                                           value="<?= e($choice['id']) ?>"
                                                           data-category="<?= e($component['category_id']) ?>"
                                                           data-needed="<?= e($needed) ?>"
                                                           <?= $needed === 1 ? 'required' : '' ?>
                                                           <?= !empty($choice['sold_out']) ? 'disabled' : '' ?>>
                                                    <span><?= e($choice['name']) ?></span>
                                                    <span class="muted"><?= !empty($choice['sold_out']) ? 'Sold out' : e(money($choice['price_paisa'])) ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </fieldset>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                                <button class="btn btn--primary btn--small">Add combo</button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h2 class="section-title">Menu</h2>
        <form class="search-form" id="menu-search-form">
            <label class="visually-hidden" for="menu-q">Search counter menu</label>
            <input id="menu-q" type="search" placeholder="Search items">
        </form>
        <?php foreach ($catalog as $category): ?>
            <section data-category>
                <h3><?= e($category['name']) ?></h3>
                <div class="menu-grid">
                    <?php foreach ($category['items'] as $item): ?>
                        <article class="menu-card" data-item-name="<?= e(mb_strtolower($item['name'])) ?>">
                            <div class="menu-card-body">
                                <h3><?= e($item['name']) ?></h3>
                                <p class="muted"><?= e(money($item['price_paisa'])) ?> · <?= $item['fulfilment_source'] === 'inventory' ? 'Inventory' : 'Kitchen' ?></p>
                                <?php if ($item['sold_out']): ?>
                                    <span class="badge badge--terracotta"><?= icon('alert-circle') ?> Sold out</span>
                                <?php elseif ($item['option_groups'] !== []): ?>
                                    <details>
                                        <summary class="btn btn--secondary btn--small">Customise</summary>
                                        <form class="stack-small customise-form" data-item-id="<?= e($item['id']) ?>">
                                            <?php foreach ($item['option_groups'] as $group): ?>
                                                <fieldset class="option-group">
                                                    <legend><?= e($group['name']) ?><?= !empty($group['is_required']) ? ' (required)' : '' ?></legend>
                                                    <?php foreach ($group['options'] as $option): ?>
                                                        <label class="option-row">
                                                            <input type="<?= $group['selection'] === 'single' ? 'radio' : 'checkbox' ?>"
                                                                   name="option_ids" value="<?= e($option['id']) ?>"
                                                                   <?= !empty($group['is_required']) && $group['selection'] === 'single' ? 'required' : '' ?>>
                                                            <span><?= e($option['name']) ?></span>
                                                            <span class="muted"><?= (int) $option['price_add_on_paisa'] > 0 ? '+' . e(money($option['price_add_on_paisa'])) : 'Included' ?></span>
                                                        </label>
                                                    <?php endforeach; ?>
                                                </fieldset>
                                            <?php endforeach; ?>
                                            <button class="btn btn--primary btn--small">Add to order</button>
                                        </form>
                                    </details>
                                <?php else: ?>
                                    <button type="button" class="btn btn--primary btn--small" data-add-item="<?= e($item['id']) ?>">Add</button>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </section>

    <aside class="card stack builder-cart" aria-label="Current order">
        <h2>Current order</h2>
        <div id="builder-lines"><p class="muted">Nothing added yet. Tap an item to add one.</p></div>
        <div class="row-between"><strong>Total</strong><strong id="builder-total">Rs 0</strong></div>
        <form id="builder-form" class="stack-small">
            <div class="field"><label for="customer_name">Customer name <span class="muted">(optional)</span></label>
                <input id="customer_name" name="customer_name" maxlength="100" placeholder="Walk-in"></div>
            <div class="field"><label for="student_id">Student ID <span class="muted">(optional, links their account)</span></label>
                <input id="student_id" name="student_id" maxlength="30" placeholder="2024-0153"></div>
            <div class="field"><label for="table_number">Table <span class="muted">(optional)</span></label>
                <select id="table_number" name="table_number">
                    <option value="">Counter collection</option>
                    <?php foreach ($tables as $table): ?>
                        <option value="<?= e($table['number']) ?>">Table <?= e($table['number']) ?><?= $table['area_name'] ? ' · ' . e($table['area_name']) : '' ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="field"><label for="customer_note">Note <span class="muted">(optional)</span></label>
                <input id="customer_note" name="customer_note" maxlength="300"></div>
            <div class="field"><label for="promo_code">Promo code <span class="muted">(optional)</span></label>
                <input id="promo_code" name="promo_code" maxlength="40" autocomplete="off" style="text-transform:uppercase"></div>
            <div id="builder-estimate" class="pricing-breakdown" aria-live="polite"></div>
            <div class="field"><label for="amount_received">Cash received now <span class="muted">(leave empty to pay later)</span></label>
                <input id="amount_received" name="amount_received" inputmode="decimal" placeholder="500"></div>
            <?php if (!$pinWindowValid): ?>
                <div class="field"><label for="builder-pin">Your PIN <span class="muted">(needed to take cash now)</span></label>
                    <input id="builder-pin" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="off"></div>
            <?php else: ?>
                <p class="muted"><?= icon('check-circle') ?> PIN verified for cash in this window.</p>
            <?php endif; ?>
            <p class="muted" id="builder-change"></p>
            <button class="btn btn--primary btn--block" id="builder-submit">Create order</button>
        </form>
        <p class="field-error" id="builder-error" role="alert"></p>
        <p id="builder-result" role="status"></p>
    </aside>
</div>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
    var lines = []; // {menu_item_id, option_ids, quantity, note, label, unit_paisa}
    var prices = {};
    <?php foreach ($catalog as $category): foreach ($category['items'] as $item): ?>
    prices[<?= (int) $item['id'] ?>] = {name: <?= json_encode($item['name']) ?>, price: <?= (int) $item['price_paisa'] ?>,
        options: {<?php foreach ($item['option_groups'] as $group): foreach ($group['options'] as $option): ?><?= (int) $option['id'] ?>: {label: <?= json_encode($group['name'] . ': ' . $option['name']) ?>, price: <?= (int) $option['price_add_on_paisa'] ?>},<?php endforeach; endforeach; ?>}};
    <?php endforeach; endforeach; ?>

    function fmt(paisa) { return 'Rs ' + (paisa / 100).toLocaleString('en-PK', {maximumFractionDigits: paisa % 100 ? 2 : 0}); }
    var studentDiscountPct = <?= $studentDiscountPct ?>;
    var taxRateBp = <?= $taxRateBp ?>;
    var pricesIncludeTax = <?= $pricesIncludeTax ? 'true' : 'false' ?>;
    function estimate(subtotal) {
        var studentId = document.getElementById('student_id').value.trim();
        var discount = studentId ? Math.floor(subtotal * studentDiscountPct / 100) : 0;
        var taxable = Math.max(0, subtotal - discount);
        var tax = 0, total = taxable;
        if (taxRateBp > 0 && pricesIncludeTax) tax = Math.round(taxable * taxRateBp / (10000 + taxRateBp));
        else if (taxRateBp > 0) { tax = Math.round(taxable * taxRateBp / 10000); total = taxable + tax; }
        return {discount: discount, tax: tax, total: total, studentId: studentId};
    }
    function renderEstimate(subtotal) {
        var est = estimate(subtotal);
        var rows = '<div class="row-between pricing-row"><span>Subtotal</span><span>' + fmt(subtotal) + '</span></div>';
        if (est.studentId && studentDiscountPct > 0) {
            rows += '<div class="row-between pricing-row"><span>Student discount (' + studentDiscountPct + '%)</span><span>−' + fmt(est.discount) + '</span></div>';
        } else if (studentDiscountPct > 0) {
            rows += '<p class="muted">Enter a student ID for the ' + studentDiscountPct + '% student discount.</p>';
        }
        if (taxRateBp > 0) {
            rows += '<div class="row-between pricing-row"><span>Tax (' + (taxRateBp / 100) + '%)' +
                (pricesIncludeTax ? ' · included in prices' : '') + '</span><span>' + fmt(est.tax) + '</span></div>';
        }
        rows += '<div class="row-between pricing-row pricing-row--total"><strong>Estimated total</strong><strong>' + fmt(est.total) + '</strong></div>';
        rows += '<p class="muted">Happy hour and promo code are applied by the server; the final total is shown after creating the order.</p>';
        document.getElementById('builder-estimate').innerHTML = rows;
        return est.total;
    }
    function render() {
        var box = document.getElementById('builder-lines');
        if (!lines.length) { box.innerHTML = '<p class="muted">Nothing added yet. Tap an item to add one.</p>'; }
        else {
            box.innerHTML = lines.map(function (line, i) {
                return '<div class="row-between builder-line"><span>' + line.quantity + ' × ' + OK.esc(line.label) + '</span>' +
                    '<span>' + fmt(line.unit_paisa * line.quantity) +
                    ' <button type="button" class="linklike" data-dec="' + i + '" aria-label="One less">−</button>' +
                    ' <button type="button" class="linklike" data-inc="' + i + '" aria-label="One more">+</button>' +
                    ' <button type="button" class="linklike linklike--danger" data-remove="' + i + '">Remove</button></span></div>';
            }).join('');
        }
        var subtotal = lines.reduce(function (sum, l) { return sum + l.unit_paisa * l.quantity; }, 0);
        var total = renderEstimate(subtotal);
        document.getElementById('builder-total').textContent = fmt(total);
        updateChange(total);
        box.querySelectorAll('[data-inc]').forEach(function (b) { b.onclick = function () { lines[b.dataset.inc].quantity++; render(); }; });
        box.querySelectorAll('[data-dec]').forEach(function (b) { b.onclick = function () { var l = lines[b.dataset.dec]; l.quantity--; if (l.quantity < 1) lines.splice(b.dataset.dec, 1); render(); }; });
        box.querySelectorAll('[data-remove]').forEach(function (b) { b.onclick = function () { lines.splice(b.dataset.remove, 1); render(); }; });
    }
    function updateChange(total) {
        var received = parseFloat(document.getElementById('amount_received').value);
        var el = document.getElementById('builder-change');
        if (isNaN(received)) { el.textContent = ''; return; }
        if (total === undefined) {
            total = estimate(lines.reduce(function (s, l) { return s + l.unit_paisa * l.quantity; }, 0)).total;
        }
        var change = Math.round(received * 100) - total;
        el.textContent = change >= 0 ? 'Change due: ' + fmt(change) : 'Not enough: ' + fmt(-change) + ' more needed.';
    }
    function addLine(itemId, optionIds) {
        var item = prices[itemId];
        if (!item) return;
        var unit = item.price, labels = [];
        optionIds.forEach(function (id) { if (item.options[id]) { unit += item.options[id].price; labels.push(item.options[id].label); } });
        var key = itemId + '|' + optionIds.slice().sort().join(',');
        var existing = lines.find(function (l) { return l.key === key; });
        if (existing) existing.quantity++;
        else lines.push({key: key, menu_item_id: itemId, option_ids: optionIds, quantity: 1, note: null,
            label: item.name + (labels.length ? ' (' + labels.join(', ') + ')' : ''), unit_paisa: unit});
        render();
    }
    document.querySelectorAll('[data-add-item]').forEach(function (btn) {
        btn.addEventListener('click', function () { addLine(parseInt(btn.dataset.addItem, 10), []); });
    });
    document.querySelectorAll('.customise-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var ids = Array.from(form.querySelectorAll('input[name="option_ids"]:checked')).map(function (el) { return parseInt(el.value, 10); });
            addLine(parseInt(form.dataset.itemId, 10), ids);
            form.closest('details').open = false;
        });
    });
    document.querySelectorAll('.combo-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var error = document.getElementById('builder-error');
            var choices = {};
            var valid = true;
            form.querySelectorAll('input[data-category]:checked').forEach(function (el) {
                var category = el.dataset.category;
                choices[category] = choices[category] || [];
                choices[category].push(parseInt(el.value, 10));
            });
            form.querySelectorAll('input[data-needed]').forEach(function (el) {
                var category = el.dataset.category;
                var needed = parseInt(el.dataset.needed, 10);
                if ((choices[category] || []).length !== needed) valid = false;
            });
            if (!valid) {
                error.textContent = 'Choose the exact number of items for each combo category.';
                return;
            }
            error.textContent = '';
            var comboId = parseInt(form.dataset.comboId, 10);
            var key = 'combo:' + comboId + ':' + JSON.stringify(choices);
            var existing = lines.find(function (l) { return l.key === key; });
            if (existing) existing.quantity++;
            else lines.push({
                key: key, combo_id: comboId, choices: choices, menu_item_id: null, option_ids: [],
                quantity: 1, note: null, label: form.dataset.comboName + ' (combo)',
                unit_paisa: parseInt(form.dataset.comboPrice, 10)
            });
            render();
        });
    });
    document.getElementById('student_id').addEventListener('input', render);
    document.getElementById('barcode-form').addEventListener('submit', function (event) {
        event.preventDefault();
        var code = document.getElementById('barcode').value.trim();
        var error = document.getElementById('barcode-error');
        error.textContent = '';
        if (!code) return;
        OK.api('/api/counter/menu?barcode=' + encodeURIComponent(code), {silent: true}).then(function (data) {
            addLine(data.item.id, []);
            document.getElementById('barcode').value = '';
            OK.toast(data.item.name + ' added.');
        }).catch(function () { error.textContent = 'Item not found'; });
    });
    // Camera barcode scan where the browser supports it (Chrome on Android and desktop).
    (function () {
        var btn = document.getElementById('scan-camera');
        if (!btn || !('BarcodeDetector' in window) || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return;
        btn.hidden = false;
        var box = document.getElementById('scan-box'), video = document.getElementById('scan-video'), stream = null, timer = null;
        function stop() { if (timer) { clearInterval(timer); timer = null; } if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; } box.hidden = true; }
        document.getElementById('scan-stop').addEventListener('click', stop);
        btn.addEventListener('click', function () {
            var detector = new BarcodeDetector({formats: ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'qr_code']});
            navigator.mediaDevices.getUserMedia({video: {facingMode: 'environment'}}).then(function (s) {
                stream = s; video.srcObject = s; box.hidden = false; return video.play();
            }).then(function () {
                timer = setInterval(function () {
                    detector.detect(video).then(function (codes) {
                        if (!codes.length) return;
                        document.getElementById('barcode').value = codes[0].rawValue;
                        stop();
                        document.getElementById('barcode-form').dispatchEvent(new Event('submit', {cancelable: true}));
                    }).catch(function () {});
                }, 400);
            }).catch(function () { stop(); document.getElementById('barcode-error').textContent = 'Camera is not available or permission was refused.'; });
        });
    })();
    document.getElementById('menu-q').addEventListener('input', function (event) {
        var q = event.target.value.trim().toLowerCase();
        document.querySelectorAll('[data-item-name]').forEach(function (card) {
            card.style.display = !q || card.dataset.itemName.includes(q) ? '' : 'none';
        });
    });
    document.getElementById('amount_received').addEventListener('input', function () { updateChange(); });
    document.getElementById('builder-form').addEventListener('submit', function (event) {
        event.preventDefault();
        var error = document.getElementById('builder-error');
        var result = document.getElementById('builder-result');
        error.textContent = ''; result.textContent = '';
        if (!lines.length) { error.textContent = 'Add at least one item first.'; return; }
        var form = event.target;
        var payload = {
            items: lines.map(function (l) {
                return l.combo_id
                    ? {combo_id: l.combo_id, choices: l.choices, quantity: l.quantity, note: l.note}
                    : {menu_item_id: l.menu_item_id, option_ids: l.option_ids, quantity: l.quantity, note: l.note};
            }),
            customer_name: form.customer_name.value, student_id: form.student_id.value,
            table_number: form.table_number.value, customer_note: form.customer_note.value,
            promo_code: form.promo_code.value,
            pin: form.pin ? form.pin.value : '',
            amount_received: form.amount_received.value
        };
        OK.api('/api/counter/orders', {method: 'POST', data: payload, silent: true}).then(function (data) {
            var order = data.order;
            result.innerHTML = 'Order <strong>' + OK.esc(order.number) + '</strong> created · ' + OK.esc(order.status_label) +
                ' · Total ' + OK.esc(order.total) +
                (order.pricing && order.pricing.discount_paisa ? ' (discount ' + OK.esc(fmt(order.pricing.discount_paisa)) + ')' : '') +
                (order.pricing && order.pricing.tax_paisa ? ' · Tax ' + OK.esc(fmt(order.pricing.tax_paisa)) : '') +
                (order.payment ? ' · Change due: ' + OK.esc(order.payment.change_due) : ' · Awaiting payment') +
                ' <a href="' + OK.url('/counter') + '">Back to queue</a>';
            lines = []; form.reset(); render();
        }).catch(function (err) { error.textContent = err.message; });
    });
    render();
})();
</script>
