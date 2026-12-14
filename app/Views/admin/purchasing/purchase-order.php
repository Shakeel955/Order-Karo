<?php
/** One purchase order: printable, draft editing, status moves and goods received. */
$po = $po ?? [];
$stockItems = $stockItems ?? [];
$qty = static fn (int $milli, string $unit = ''): string => \App\Services\StockService::formatQty($milli, $unit);
$total = 0;
foreach ($po['items'] ?? [] as $line) {
    $total += (int) round((int) $line['quantity_milli'] * (int) $line['expected_unit_cost_paisa'] / 1000);
}
$currentLines = [];
foreach ($po['items'] ?? [] as $line) {
    $currentLines[(int) $line['stock_item_id']] = $line;
}
?>
<div class="page-head">
    <div><h1>Purchase order <?= e($po['number']) ?> <?= status_badge($po['status']) ?></h1>
    <p class="muted"><?= e($po['supplier_name']) ?><?= !empty($po['supplier_contact']) ? ' · ' . e($po['supplier_contact']) : '' ?>
    <?= !empty($po['payment_terms']) ? ' · Terms: ' . e($po['payment_terms']) : '' ?>
    · Created <?= e(\App\Core\Clock::format($po['created_at'])) ?><?= !empty($po['sent_at']) ? ' · Sent ' . e(\App\Core\Clock::format($po['sent_at'])) : '' ?></p>
    <?php if (!empty($po['note'])): ?><p class="muted">Note: <?= e($po['note']) ?></p><?php endif; ?></div>
    <div class="page-actions">
        <button class="btn btn--primary" type="button" onclick="window.print()">Print PO</button>
        <a class="btn btn--ghost" href="<?= e(url('/admin/purchasing')) ?>">All purchasing</a>
    </div>
</div>

<section class="card stack">
    <h2>Lines</h2>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Item</th><th class="num">Ordered</th><th class="num">Received</th><th class="num">Expected unit cost</th><th class="num">Line total</th><th>Receive goods</th></tr></thead>
        <tbody>
        <?php foreach ($po['items'] ?? [] as $line): ?>
            <tr>
                <td><strong><?= e($line['stock_name']) ?></strong><?= (int) $line['is_perishable'] ? ' <span class="badge badge--slate">Perishable</span>' : '' ?></td>
                <td class="num"><?= e($qty((int) $line['quantity_milli'], (string) $line['unit'])) ?></td>
                <td class="num"><?= e($qty((int) $line['received_milli'], (string) $line['unit'])) ?></td>
                <td class="num"><?= e(money($line['expected_unit_cost_paisa'])) ?></td>
                <td class="num"><?= e(money((int) round((int) $line['quantity_milli'] * (int) $line['expected_unit_cost_paisa'] / 1000))) ?></td>
                <td>
                    <?php if (in_array($po['status'], ['sent', 'partly_received'], true)): ?>
                    <details><summary>Receive</summary>
                        <form method="post" action="<?= e(url('/admin/purchasing/purchase-order-items/' . $line['id'] . '/receive')) ?>" class="stack-small">
                            <?= csrf_field() ?>
                            <div class="field"><label>Quantity (<?= e($line['unit']) ?>) <input type="number" name="quantity" step="0.001" min="0.001" required
                                value="<?= e(\App\Services\StockService::formatQty(max(0, (int) $line['quantity_milli'] - (int) $line['received_milli']))) ?>"></label></div>
                            <div class="field"><label>Batch number <input type="text" name="batch_number" maxlength="60" <?= (int) $line['is_perishable'] ? 'required' : '' ?>></label></div>
                            <div class="field"><label>Expiry date <input type="date" name="expiry_date" <?= (int) $line['is_perishable'] ? 'required' : '' ?>></label></div>
                            <div class="field"><label>Unit cost (Rs) <input type="text" name="unit_cost" inputmode="decimal" value="<?= e(\App\Core\Money::toInput((int) $line['expected_unit_cost_paisa'])) ?>"></label></div>
                            <button class="btn btn--primary btn--small">Receive into stock</button>
                        </form>
                    </details>
                    <?php elseif ($po['status'] === 'draft'): ?><span class="muted">Send the PO first</span>
                    <?php else: ?><span class="muted">—</span><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th colspan="4">Expected total</th><th class="num"><?= e(money($total)) ?></th><th></th></tr></tfoot>
    </table></div>

    <?php if ($po['status'] === 'draft'): ?>
        <div class="form-grid grid-2">
            <form method="post" action="<?= e(url('/admin/purchasing/purchase-orders/' . $po['id'] . '/status')) ?>">
                <?= csrf_field() ?><input type="hidden" name="status" value="sent">
                <button class="btn btn--primary">Mark as sent to supplier</button>
            </form>
            <form method="post" action="<?= e(url('/admin/purchasing/purchase-orders/' . $po['id'] . '/status')) ?>"
                  onsubmit="return OK.confirmDialog('Cancel purchase order <?= e($po['number']) ?>?')">
                <?= csrf_field() ?><input type="hidden" name="status" value="cancelled">
                <button class="btn btn--danger">Cancel purchase order</button>
            </form>
        </div>
    <?php elseif ($po['status'] === 'sent'): ?>
        <form method="post" action="<?= e(url('/admin/purchasing/purchase-orders/' . $po['id'] . '/status')) ?>"
              onsubmit="return OK.confirmDialog('Cancel purchase order <?= e($po['number']) ?>?')">
            <?= csrf_field() ?><input type="hidden" name="status" value="cancelled">
            <button class="btn btn--danger">Cancel purchase order</button>
        </form>
    <?php endif; ?>
</section>

<?php if ($po['status'] === 'draft'): ?>
<section class="card stack">
    <h2>Edit draft lines</h2>
    <form method="post" action="<?= e(url('/admin/purchasing/purchase-orders/' . $po['id'])) ?>" class="stack-small">
        <?= csrf_field() ?>
        <div class="field"><label for="po-edit-note">Note</label><input type="text" id="po-edit-note" name="note" maxlength="300" value="<?= e($po['note'] ?? '') ?>"></div>
        <fieldset class="option-group"><legend>Items (tick, quantity, expected unit cost in Rs)</legend>
            <?php foreach ($stockItems as $item): ?>
                <?php $line = $currentLines[(int) $item['id']] ?? null; ?>
                <div class="row-between">
                    <label class="option-row"><input type="checkbox" name="stock_item_ids[]" value="<?= (int) $item['id'] ?>" <?= checked($line !== null) ?>>
                    <span><?= e($item['name']) ?> <span class="muted">(<?= e($item['unit']) ?>)</span></span></label>
                    <span><label>Qty <input type="number" name="quantity[<?= (int) $item['id'] ?>]" step="0.001" min="0" style="width:90px"
                        value="<?= $line ? e(\App\Services\StockService::formatQty((int) $line['quantity_milli'])) : '' ?>"></label>
                    <label>Rs/unit <input type="text" name="expected_cost[<?= (int) $item['id'] ?>]" inputmode="decimal" style="width:90px"
                        value="<?= $line ? e(\App\Core\Money::toInput((int) $line['expected_unit_cost_paisa'])) : '' ?>"></label></span>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <button class="btn btn--primary">Save draft</button>
    </form>
</section>
<?php endif; ?>

<section class="card stack">
    <h2>Goods received</h2>
    <?php if (empty($po['receipts'])): ?><p class="muted">Nothing received yet.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>When</th><th>Item</th><th class="num">Quantity</th><th class="num">Unit cost</th><th>Received by</th></tr></thead>
        <tbody>
        <?php foreach ($po['receipts'] as $receipt): ?>
            <tr><td><?= e(\App\Core\Clock::format($receipt['created_at'])) ?></td><td><?= e($receipt['stock_name']) ?></td>
            <td class="num"><?= e($qty((int) $receipt['quantity_milli'], (string) $receipt['unit'])) ?></td>
            <td class="num"><?= e(money($receipt['unit_cost_paisa'])) ?></td><td><?= e($receipt['received_by_name'] ?? '—') ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
