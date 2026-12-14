<?php
/** Purchasing: suppliers, purchase orders, wastage review/report, expiry batches. */
$suppliers = $suppliers ?? [];
$purchaseOrders = $purchaseOrders ?? [];
$wastage = $wastage ?? [];
$wastageReport = $wastageReport ?? ['by_reason' => [], 'by_item' => [], 'by_staff' => [], 'cost_paisa' => 0];
$batches = $batches ?? [];
$stockItems = $stockItems ?? [];
$status = $status ?? '';
$from = $from ?? null;
$to = $to ?? null;
$activeSuppliers = array_filter($suppliers, fn (array $s) => (int) $s['is_active']);
$qty = static fn (int $milli, string $unit = ''): string => \App\Services\StockService::formatQty($milli, $unit);
$supplierFields = static function (?array $supplier) use ($stockItems): void {
    $linked = array_map(fn (array $i) => (int) $i['id'], $supplier['items'] ?? []);
    ?>
    <div class="grid-2">
        <div class="field"><label>Name * <input type="text" name="name" required maxlength="120" value="<?= e($supplier['name'] ?? '') ?>"></label></div>
        <div class="field"><label>Contact <input type="text" name="contact" maxlength="200" value="<?= e($supplier['contact'] ?? '') ?>" placeholder="Phone / person"></label></div>
        <div class="field"><label>Payment terms <input type="text" name="payment_terms" maxlength="120" value="<?= e($supplier['payment_terms'] ?? '') ?>" placeholder="e.g. Cash on delivery"></label></div>
    </div>
    <fieldset class="option-group"><legend>Supplies these stock items</legend>
        <?php foreach ($stockItems as $item): ?>
            <label class="option-row"><input type="checkbox" name="stock_item_ids[]" value="<?= (int) $item['id'] ?>" <?= checked(in_array((int) $item['id'], $linked, true)) ?>>
            <span><?= e($item['name']) ?> <span class="muted">(<?= e($item['unit']) ?>)</span></span></label>
        <?php endforeach; ?>
        <?php if ($stockItems === []): ?><p class="muted">No stock items yet — add them under <a href="<?= e(url('/admin/stock')) ?>">Stock</a>.</p><?php endif; ?>
    </fieldset>
    <input type="hidden" name="is_active" value="0">
    <label class="option-row"><input type="checkbox" name="is_active" value="1" <?= checked($supplier === null || (bool) $supplier['is_active']) ?>><span>Active</span></label>
    <?php
};
?>
<div class="page-head">
    <div><h1>Purchasing</h1><p class="muted">Suppliers, purchase orders, goods received, wastage and expiry.</p></div>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/stock')) ?>">Stock</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/insights')) ?>">Reorder suggestions</a>
    </div>
</div>

<div class="filter-row">
    <a class="filter-chip" href="#suppliers">Suppliers</a>
    <a class="filter-chip" href="#purchase-orders">Purchase orders</a>
    <a class="filter-chip" href="#wastage">Wastage review</a>
    <a class="filter-chip" href="#expiry">Expiry batches</a>
</div>

<section class="card stack" id="suppliers">
    <h2>Suppliers</h2>
    <?php if ($suppliers === []): ?><p class="muted">No suppliers yet.</p><?php endif; ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Supplier</th><th>Contact</th><th>Terms</th><th>Supplies</th><th class="num">POs</th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($suppliers as $supplier): ?>
            <tr>
                <td><strong><?= e($supplier['name']) ?></strong></td>
                <td><?= e($supplier['contact'] ?? '—') ?></td>
                <td><?= e($supplier['payment_terms'] ?? '—') ?></td>
                <td><?= e(implode(', ', array_map(fn (array $i) => $i['name'], $supplier['items'] ?? [])) ?: '—') ?></td>
                <td class="num"><?= e($supplier['po_count'] ?? 0) ?></td>
                <td><?= (int) $supplier['is_active'] ? '<span class="badge badge--olive">Active</span>' : '<span class="badge badge--terracotta">Deactivated</span>' ?></td>
                <td>
                    <details><summary>Edit</summary>
                        <form method="post" action="<?= e(url('/admin/purchasing/suppliers/' . $supplier['id'])) ?>" class="stack-small">
                            <?= csrf_field() ?><?php $supplierFields($supplier); ?>
                            <button class="btn btn--primary btn--small">Save supplier</button>
                        </form>
                    </details>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/purchasing/suppliers/' . $supplier['id'] . '/active')) ?>"><?= csrf_field() ?><input type="hidden" name="is_active" value="<?= (int) $supplier['is_active'] ? '0' : '1' ?>"><button class="linklike"><?= (int) $supplier['is_active'] ? 'Deactivate' : 'Restore' ?></button></form> ·
                    <form class="inline-form" method="post" action="<?= e(url('/admin/purchasing/suppliers/' . $supplier['id'] . '/delete')) ?>" onsubmit="return OK.confirmDialog('Delete this supplier? Only possible with no purchase orders.')"><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <h3>Add supplier</h3>
    <form method="post" action="<?= e(url('/admin/purchasing/suppliers')) ?>" class="stack-small">
        <?= csrf_field() ?><?php $supplierFields(null); ?>
        <button class="btn btn--primary">Add supplier</button>
    </form>
</section>

<section class="card stack" id="purchase-orders">
    <h2>Purchase orders</h2>
    <div class="filter-row">
        <a class="filter-chip<?= $status === '' ? ' is-active' : '' ?>" href="<?= e(url('/admin/purchasing')) ?>">All</a>
        <?php foreach (['draft', 'sent', 'partly_received', 'received', 'cancelled'] as $s): ?>
            <a class="filter-chip<?= $status === $s ? ' is-active' : '' ?>" href="<?= e(url('/admin/purchasing?status=' . $s)) ?>"><?= e(status_label($s)) ?></a>
        <?php endforeach; ?>
    </div>
    <?php if ($purchaseOrders === []): ?><div class="empty"><p>No purchase orders<?= $status !== '' ? ' with this status' : '' ?>.</p></div>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>PO</th><th>Supplier</th><th>Status</th><th class="num">Lines</th><th class="num">Expected total</th><th>Created</th><th>Note</th></tr></thead>
        <tbody>
        <?php foreach ($purchaseOrders as $po): ?>
            <tr>
                <td><a href="<?= e(url('/admin/purchasing/purchase-orders/' . $po['id'])) ?>"><strong><?= e($po['number']) ?></strong></a></td>
                <td><?= e($po['supplier_name']) ?></td>
                <td><?= status_badge($po['status']) ?></td>
                <td class="num"><?= e($po['line_count']) ?></td>
                <td class="num"><?= e(money((int) round((float) $po['expected_total_paisa']))) ?></td>
                <td><?= e(\App\Core\Clock::format($po['created_at'])) ?></td>
                <td><?= e($po['note'] ?? '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>

    <h3>New purchase order</h3>
    <form method="post" action="<?= e(url('/admin/purchasing/purchase-orders')) ?>" class="stack-small">
        <?= csrf_field() ?>
        <div class="grid-2">
            <div class="field"><label for="po-supplier">Supplier *</label>
                <select id="po-supplier" name="supplier_id" required>
                    <option value="">Choose a supplier</option>
                    <?php foreach ($activeSuppliers as $supplier): ?><option value="<?= (int) $supplier['id'] ?>"><?= e($supplier['name']) ?></option><?php endforeach; ?>
                </select></div>
            <div class="field"><label for="po-note">Note</label><input type="text" id="po-note" name="note" maxlength="300"></div>
        </div>
        <fieldset class="option-group"><legend>Items to order (tick, quantity, expected unit cost in Rs)</legend>
            <?php foreach ($stockItems as $item): ?>
                <div class="row-between">
                    <label class="option-row"><input type="checkbox" name="stock_item_ids[]" value="<?= (int) $item['id'] ?>">
                    <span><?= e($item['name']) ?> <span class="muted">(<?= e($item['unit']) ?> · on hand <?= e($qty((int) $item['on_hand_milli'])) ?><?= !empty($item['is_low']) ? ' · low' : '' ?>)</span></span></label>
                    <span><label>Qty <input type="number" name="quantity[<?= (int) $item['id'] ?>]" step="0.001" min="0" style="width:90px"></label>
                    <label>Rs/unit <input type="text" name="expected_cost[<?= (int) $item['id'] ?>]" inputmode="decimal" style="width:90px"></label></span>
                </div>
            <?php endforeach; ?>
            <?php if ($stockItems === []): ?><p class="muted">No stock items yet.</p><?php endif; ?>
        </fieldset>
        <button class="btn btn--primary">Create draft purchase order</button>
    </form>

    <h3>Draft from low stock</h3>
    <form method="post" action="<?= e(url('/admin/purchasing/purchase-orders/draft-low-stock')) ?>" class="form-grid grid-2">
        <?= csrf_field() ?>
        <div class="field"><label for="low-supplier">Supplier *</label>
            <select id="low-supplier" name="supplier_id" required>
                <option value="">Choose a supplier</option>
                <?php foreach ($activeSuppliers as $supplier): ?><option value="<?= (int) $supplier['id'] ?>"><?= e($supplier['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div><button class="btn btn--secondary">Create draft from low-stock list</button></div>
    </form>
</section>

<section class="card stack" id="wastage">
    <h2>Wastage review</h2>
    <p class="muted">Entries are recorded by staff and cannot be edited — review them here with a comment.</p>
    <?php if ($wastage === []): ?><p class="muted">No wastage recorded.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>When</th><th>Item</th><th>Quantity</th><th>Reason</th><th>Reported by</th><th>Review</th></tr></thead>
        <tbody>
        <?php foreach ($wastage as $entry): ?>
            <tr>
                <td><?= e(\App\Core\Clock::format($entry['created_at'])) ?></td>
                <td><strong><?= e($entry['item_name']) ?></strong></td>
                <td><?= (int) $entry['quantity_milli'] > 0 ? e($qty((int) $entry['quantity_milli'], (string) ($entry['unit'] ?? ''))) : e($entry['quantity_units']) . ' units' ?></td>
                <td><?= e(ucfirst((string) $entry['reason'])) ?><?= !empty($entry['note']) ? '<br><span class="muted">' . e($entry['note']) . '</span>' : '' ?></td>
                <td><?= e($entry['reported_by_name'] ?? '—') ?></td>
                <td>
                    <?php if (!empty($entry['reviewed_at'])): ?>
                        <span class="badge badge--olive"><?= icon('check-circle') ?> Reviewed</span>
                        <br><span class="muted"><?= e($entry['reviewed_by_name'] ?? '') ?> · <?= e(\App\Core\Clock::format($entry['reviewed_at'])) ?>
                        <?= !empty($entry['review_comment']) ? '· ' . e($entry['review_comment']) : '' ?></span>
                    <?php else: ?>
                        <form method="post" action="<?= e(url('/admin/purchasing/wastage/' . $entry['id'] . '/review')) ?>" class="stack-small">
                            <?= csrf_field() ?>
                            <div class="field"><label>Comment <input type="text" name="comment" maxlength="300"></label></div>
                            <button class="btn btn--secondary btn--small">Mark reviewed</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>

    <h3>Wastage report</h3>
    <form class="filter-form" method="get" action="<?= e(url('/admin/purchasing')) ?>">
        <div class="field"><label for="w-from">From</label><input type="date" id="w-from" name="from" value="<?= e($from ?? '') ?>"></div>
        <div class="field"><label for="w-to">To</label><input type="date" id="w-to" name="to" value="<?= e($to ?? '') ?>"></div>
        <button class="btn btn--primary btn--small">Filter report</button>
        <a class="btn btn--secondary btn--small" href="<?= e(url('/admin/reports/wastage')) ?>">Full wastage report</a>
    </form>
    <p>Estimated stock cost of wastage in period: <strong><?= e(money($wastageReport['cost_paisa'] ?? 0)) ?></strong></p>
    <div class="grid-2">
        <div><h4>By reason</h4>
            <?php foreach ($wastageReport['by_reason'] as $row): ?>
                <div class="row-between"><span><?= e(ucfirst((string) $row['reason'])) ?></span><span><?= e($row['entries']) ?> entries · <?= e($qty((int) $row['quantity_milli'])) ?> · <?= e($row['quantity_units']) ?> units</span></div>
            <?php endforeach; ?>
            <?php if ($wastageReport['by_reason'] === []): ?><p class="muted">None.</p><?php endif; ?>
        </div>
        <div><h4>By item</h4>
            <?php foreach ($wastageReport['by_item'] as $row): ?>
                <div class="row-between"><span><?= e($row['item_name']) ?></span><span><?= e($row['entries']) ?> entries · <?= e($qty((int) $row['quantity_milli'])) ?> · <?= e($row['quantity_units']) ?> units</span></div>
            <?php endforeach; ?>
            <?php if ($wastageReport['by_item'] === []): ?><p class="muted">None.</p><?php endif; ?>
        </div>
        <div><h4>By staff</h4>
            <?php foreach ($wastageReport['by_staff'] as $row): ?>
                <div class="row-between"><span><?= e($row['reported_by_name'] ?? 'Unknown') ?></span><span><?= e($row['entries']) ?> entries</span></div>
            <?php endforeach; ?>
            <?php if ($wastageReport['by_staff'] === []): ?><p class="muted">None.</p><?php endif; ?>
        </div>
    </div>
</section>

<section class="card stack" id="expiry">
    <h2>Expiry batches</h2>
    <?php if ($batches === []): ?><p class="muted">No batches received yet.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Item</th><th>Batch</th><th>Expiry</th><th>Remaining</th><th>Supplier</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($batches as $batch): ?>
            <?php $expired = !empty($batch['expiry_date']) && $batch['expiry_date'] < \App\Core\Clock::today(); ?>
            <tr>
                <td><strong><?= e($batch['stock_name']) ?></strong></td>
                <td><?= e($batch['batch_number']) ?></td>
                <td><?= e($batch['expiry_date'] ?? '—') ?><?= $expired && empty($batch['written_off_at']) ? ' <span class="badge badge--terracotta">' . icon('alert-circle') . ' Expired</span>' : '' ?></td>
                <td class="num"><?= e($qty((int) $batch['quantity_remaining_milli'], (string) $batch['unit'])) ?></td>
                <td><?= e($batch['supplier_name'] ?? '—') ?></td>
                <td><?= !empty($batch['written_off_at']) ? '<span class="badge badge--slate">Written off</span>' : '<span class="badge badge--olive">In stock</span>' ?></td>
                <td><?php if (empty($batch['written_off_at'])): ?>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/stock/batches/' . $batch['id'] . '/write-off')) ?>" onsubmit="return OK.confirmDialog('Write off the remaining quantity of this batch as expired wastage?')"><?= csrf_field() ?><button class="linklike linklike--danger">Write off</button></form>
                <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
