<?php
/** Kitchen wastage log. */
$stockItems = $stockItems ?? [];
$menuItems = $menuItems ?? [];
$recent = $recent ?? [];
$reasons = $reasons ?? [];
$canLog = !empty($canLog);
?>
<div class="stack">
    <?php if (!$canLog): ?><p class="banner banner--info"><span>Admin view — wastage is logged by kitchen staff.</span></p><?php endif; ?>

    <?php if ($canLog): ?>
        <section class="card stack">
            <h2>Log wastage</h2>
            <form method="post" action="<?= e(url('/kitchen/wastage')) ?>" class="stack" id="wastage-form">
                <?= csrf_field() ?>
                <fieldset class="option-group">
                    <legend>What was wasted?</legend>
                    <label class="option-row"><input type="radio" name="item_type" value="stock" checked data-wastage-type>
                        <span>Stock ingredient</span></label>
                    <label class="option-row"><input type="radio" name="item_type" value="menu" data-wastage-type>
                        <span>Prepared menu item</span></label>
                </fieldset>
                <div class="field" id="wastage-stock-field">
                    <label for="wastage-stock">Stock item</label>
                    <select id="wastage-stock" name="stock_item_id" required>
                        <option value="">Choose stock item</option>
                        <?php foreach ($stockItems as $item): ?>
                            <option value="<?= e($item['id']) ?>"><?= e($item['name']) ?> (<?= e($item['unit']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <p class="muted">Quantity is in the stock item's unit.</p>
                </div>
                <div class="field" id="wastage-menu-field" hidden>
                    <label for="wastage-menu">Menu item</label>
                    <select id="wastage-menu" name="menu_item_id">
                        <option value="">Choose menu item</option>
                        <?php foreach ($menuItems as $item): ?>
                            <option value="<?= e($item['id']) ?>"><?= e($item['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="muted">Quantity is whole items; recipe ingredients are deducted.</p>
                </div>
                <div class="field">
                    <label for="wastage-qty">Quantity</label>
                    <input id="wastage-qty" name="quantity" inputmode="decimal" required placeholder="1">
                </div>
                <div class="field">
                    <label for="wastage-reason">Reason</label>
                    <select id="wastage-reason" name="reason" required>
                        <?php foreach ($reasons as $reason): ?>
                            <option value="<?= e($reason) ?>"><?= e(ucfirst($reason)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="wastage-note">Note <span class="muted">(required for Other)</span></label>
                    <input id="wastage-note" name="note" maxlength="300">
                </div>
                <button class="btn btn--primary">Log wastage</button>
            </form>
        </section>
        <script nonce="<?= e(csp_nonce()) ?>">
        document.querySelectorAll('[data-wastage-type]').forEach(function (radio) {
            radio.addEventListener('change', function () {
                var stock = radio.value === 'stock';
                document.getElementById('wastage-stock-field').hidden = !stock;
                document.getElementById('wastage-menu-field').hidden = stock;
                document.getElementById('wastage-stock').required = stock;
                document.getElementById('wastage-menu').required = !stock;
                if (stock) document.getElementById('wastage-menu').value = '';
                else document.getElementById('wastage-stock').value = '';
            });
        });
        </script>
    <?php endif; ?>

    <section class="card stack">
        <h2>Recent wastage</h2>
        <?php if ($recent === []): ?><div class="empty"><p>Nothing logged yet.</p></div><?php endif; ?>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Item</th><th>Qty</th><th>Reason</th><th>Note</th><th>By</th><th>When</th><th>Reviewed</th></tr></thead>
                <tbody>
                <?php foreach ($recent as $entry): ?>
                    <tr>
                        <td><?= e($entry['stock_name'] ?? $entry['menu_name'] ?? '—') ?></td>
                        <td><?= e(rtrim(rtrim((string) $entry['quantity'], '0'), '.')) ?></td>
                        <td><?= e(ucfirst((string) $entry['reason'])) ?></td>
                        <td><?= e($entry['note'] ?? '') ?></td>
                        <td><?= e($entry['reported_by_name'] ?? '') ?></td>
                        <td><?= e(ago($entry['created_at'])) ?></td>
                        <td><?= !empty($entry['reviewed_at']) ? '<span class="badge badge--olive">Reviewed</span>' : '<span class="badge badge--amber">Waiting</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
