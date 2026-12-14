<?php
/** Stock: items and ledger, batches, recipes, option ingredients, CSV (P2-STK, P4-EXPY). */
$items = $items ?? [];
$movements = $movements ?? [];
$batches = $batches ?? [];
$menuItems = $menuItems ?? [];
$recipes = $recipes ?? [];
$groups = $groups ?? [];
$optionIngredients = $optionIngredients ?? [];
$suppliers = $suppliers ?? [];
$units = $units ?? ['kg', 'litre', 'piece', 'gram', 'ml'];
$qty = static fn (int $milli, string $unit = ''): string => \App\Services\StockService::formatQty($milli, $unit);
$qtyInput = static fn (int $milli): string => \App\Services\StockService::formatQty($milli);
$lowCount = count(array_filter($items, fn (array $i) => !empty($i['is_low']) && (int) $i['is_active']));
?>
<div class="page-head">
    <div><h1>Stock</h1><p class="muted">On hand is the sum of the movement ledger — it is never typed in directly. <?= e($lowCount) ?> item<?= $lowCount === 1 ? '' : 's' ?> at or below threshold.</p></div>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/stock/export')) ?>">Export CSV</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/purchasing')) ?>">Purchasing</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/insights')) ?>">Reorder suggestions</a>
    </div>
</div>

<div class="filter-row">
    <a class="filter-chip" href="#stock-items">Items</a>
    <a class="filter-chip" href="#stock-batches">Batches &amp; expiry</a>
    <a class="filter-chip" href="#stock-recipes">Recipes</a>
    <a class="filter-chip" href="#stock-options">Option ingredients</a>
    <a class="filter-chip" href="#stock-movements">Movements</a>
    <a class="filter-chip" href="#stock-import">Import CSV</a>
</div>

<section class="card stack" id="stock-items">
    <h2>Stock items</h2>
    <?php if ($items === []): ?><div class="empty"><p>No stock items yet. Add the first one below.</p></div><?php endif; ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Item</th><th>On hand</th><th>Low threshold</th><th>Status</th><th>Edit / adjust / receive</th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <tr>
                <td><strong><?= e($item['name']) ?></strong><br><span class="muted"><?= e($item['unit']) ?><?= (int) $item['is_perishable'] ? ' · perishable' : '' ?></span></td>
                <td class="num"><?= e($qty((int) $item['on_hand_milli'], (string) $item['unit'])) ?></td>
                <td class="num"><?= e($qty((int) $item['low_threshold_milli'], (string) $item['unit'])) ?></td>
                <td>
                    <?php if (!(int) $item['is_active']): ?><span class="badge badge--terracotta"><?= icon('alert-circle') ?> Deactivated</span>
                    <?php elseif (!empty($item['is_low'])): ?><span class="badge badge--amber"><?= icon('clock') ?> Low stock</span>
                    <?php else: ?><span class="badge badge--olive"><?= icon('check-circle') ?> In stock</span><?php endif; ?>
                </td>
                <td>
                    <details>
                        <summary>Edit</summary>
                        <form method="post" action="<?= e(url('/admin/stock/' . $item['id'])) ?>" class="stack-small">
                            <?= csrf_field() ?>
                            <div class="field"><label>Name <input type="text" name="name" value="<?= e($item['name']) ?>" required maxlength="100"></label></div>
                            <div class="grid-2">
                                <div class="field"><label>Unit
                                    <select name="unit"><?php foreach ($units as $unit): ?><option value="<?= e($unit) ?>" <?= selected($item['unit'] === $unit) ?>><?= e($unit) ?></option><?php endforeach; ?></select></label></div>
                                <div class="field"><label>Low threshold <input type="number" name="low_threshold" step="0.001" min="0" value="<?= e($qtyInput((int) $item['low_threshold_milli'])) ?>" required></label></div>
                            </div>
                            <label class="option-row"><input type="checkbox" name="is_perishable" value="1" <?= checked((bool) $item['is_perishable']) ?>><span>Perishable (batches need an expiry date)</span></label>
                            <button class="btn btn--primary btn--small">Save item</button>
                        </form>
                    </details>
                    <details>
                        <summary>Adjust stock</summary>
                        <form method="post" action="<?= e(url('/admin/stock/' . $item['id'] . '/adjust')) ?>" class="stack-small">
                            <?= csrf_field() ?>
                            <div class="field"><label>Quantity (+ add, − remove, in <?= e($item['unit']) ?>)
                                <input type="number" name="quantity" step="0.001" required placeholder="e.g. 2 or -0.5"></label></div>
                            <div class="field"><label>Reason <input type="text" name="reason" required maxlength="200" placeholder="Count correction, spillage…"></label></div>
                            <button class="btn btn--secondary btn--small">Record adjustment</button>
                        </form>
                    </details>
                    <details>
                        <summary>Receive batch</summary>
                        <form method="post" action="<?= e(url('/admin/stock/' . $item['id'] . '/batches')) ?>" class="stack-small">
                            <?= csrf_field() ?>
                            <div class="grid-2">
                                <div class="field"><label>Quantity (<?= e($item['unit']) ?>) <input type="number" name="quantity" step="0.001" min="0.001" required></label></div>
                                <div class="field"><label>Unit cost (Rs) <input type="text" name="unit_cost" inputmode="decimal" placeholder="0"></label></div>
                                <div class="field"><label>Batch number <input type="text" name="batch_number" maxlength="60" <?= (int) $item['is_perishable'] ? 'required' : '' ?>></label></div>
                                <div class="field"><label>Expiry date <input type="date" name="expiry_date" <?= (int) $item['is_perishable'] ? 'required' : '' ?>></label></div>
                            </div>
                            <div class="field"><label>Supplier
                                <select name="supplier_id"><option value="">No supplier</option>
                                <?php foreach ($suppliers as $supplier): ?><option value="<?= (int) $supplier['id'] ?>"><?= e($supplier['name']) ?></option><?php endforeach; ?>
                                </select></label></div>
                            <button class="btn btn--secondary btn--small">Receive into stock</button>
                        </form>
                    </details>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/stock/' . $item['id'] . '/active')) ?>">
                        <?= csrf_field() ?><input type="hidden" name="is_active" value="<?= (int) $item['is_active'] ? '0' : '1' ?>">
                        <button class="linklike"><?= (int) $item['is_active'] ? 'Deactivate' : 'Restore' ?></button>
                    </form> ·
                    <form class="inline-form" method="post" action="<?= e(url('/admin/stock/' . $item['id'] . '/delete')) ?>" onsubmit="return OK.confirmDialog('Delete this stock item? Only possible when it has no history.')"><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>

    <h3>Add stock item</h3>
    <form method="post" action="<?= e(url('/admin/stock')) ?>" class="form-grid grid-2">
        <?= csrf_field() ?>
        <div class="field"><label for="st-name">Name *</label><input type="text" id="st-name" name="name" required maxlength="100" placeholder="e.g. Milk"></div>
        <div class="field"><label for="st-unit">Unit *</label>
            <select id="st-unit" name="unit"><?php foreach ($units as $unit): ?><option value="<?= e($unit) ?>"><?= e($unit) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="st-low">Low-stock threshold *</label><input type="number" id="st-low" name="low_threshold" step="0.001" min="0" required placeholder="e.g. 5"></div>
        <div class="field"><label for="st-opening">Opening quantity</label><input type="number" id="st-opening" name="opening_quantity" step="0.001" placeholder="0"></div>
        <label class="option-row"><input type="checkbox" name="is_perishable" value="1"><span>Perishable (batches need an expiry date)</span></label>
        <div><button class="btn btn--primary">Add stock item</button></div>
    </form>
</section>

<section class="card stack" id="stock-batches">
    <h2>Batches &amp; expiry</h2>
    <?php if ($batches === []): ?><p class="muted">No batches received yet.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Item</th><th>Batch</th><th>Expiry</th><th>Remaining</th><th>Unit cost</th><th>Supplier</th><th>Status</th><th>Action</th></tr></thead>
        <tbody>
        <?php foreach ($batches as $batch): ?>
            <?php $expired = !empty($batch['expiry_date']) && $batch['expiry_date'] < \App\Core\Clock::today(); ?>
            <tr>
                <td><strong><?= e($batch['stock_name']) ?></strong></td>
                <td><?= e($batch['batch_number']) ?></td>
                <td><?= e($batch['expiry_date'] ?? '—') ?><?= $expired && empty($batch['written_off_at']) ? ' <span class="badge badge--terracotta">' . icon('alert-circle') . ' Expired</span>' : '' ?></td>
                <td class="num"><?= e($qty((int) $batch['quantity_remaining_milli'], (string) $batch['unit'])) ?></td>
                <td class="num"><?= e(money($batch['unit_cost_paisa'])) ?></td>
                <td><?= e($batch['supplier_name'] ?? '—') ?></td>
                <td><?= !empty($batch['written_off_at']) ? '<span class="badge badge--slate">Written off</span>' : '<span class="badge badge--olive">In stock</span>' ?></td>
                <td>
                    <?php if (empty($batch['written_off_at'])): ?>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/stock/batches/' . $batch['id'] . '/write-off')) ?>" onsubmit="return OK.confirmDialog('Write off the remaining quantity of this batch as expired wastage?')"><?= csrf_field() ?><button class="linklike linklike--danger">Write off</button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<section class="card stack" id="stock-recipes">
    <h2>Recipes</h2>
    <p class="muted">Ingredients used by one serving of each menu item. Leave a quantity blank (or 0) for “not used”. Saving replaces the whole recipe.</p>
    <?php if ($menuItems === []): ?><p class="muted">No menu items yet.</p><?php endif; ?>
    <?php foreach ($menuItems as $menuItem): ?>
        <?php $current = []; foreach ($recipes[(int) $menuItem['id']] ?? [] as $row) { $current[(int) $row['stock_item_id']] = (int) $row['quantity_milli']; } ?>
        <details id="recipe-<?= (int) $menuItem['id'] ?>" <?= $current !== [] ? 'open' : '' ?>>
            <summary><strong><?= e($menuItem['name']) ?></strong> <span class="muted">(<?= e($menuItem['category_name']) ?>) — <?= e(count($current)) ?> ingredient<?= count($current) === 1 ? '' : 's' ?></span></summary>
            <form method="post" action="<?= e(url('/admin/stock/recipes/' . $menuItem['id'])) ?>" class="stack-small">
                <?= csrf_field() ?>
                <div class="form-grid grid-2">
                <?php foreach ($items as $stockItem): ?>
                    <div class="field"><label><?= e($stockItem['name']) ?> (<?= e($stockItem['unit']) ?> per serving)
                        <input type="number" name="ingredients[<?= (int) $stockItem['id'] ?>]" step="0.001" min="0"
                               value="<?= isset($current[(int) $stockItem['id']]) ? e($qtyInput($current[(int) $stockItem['id']])) : '' ?>" placeholder="0"></label></div>
                <?php endforeach; ?>
                </div>
                <?php if ($items === []): ?><p class="muted">Add a stock item first.</p><?php endif; ?>
                <button class="btn btn--primary btn--small">Save recipe for <?= e($menuItem['name']) ?></button>
            </form>
        </details>
    <?php endforeach; ?>
</section>

<section class="card stack" id="stock-options">
    <h2>Option ingredients</h2>
    <p class="muted">Extra stock an option uses when chosen (for example “extra cheese”). Blank or 0 means not used.</p>
    <?php $anyOption = false; foreach ($groups as $group) { if ($group['options'] !== []) { $anyOption = true; } } ?>
    <?php if (!$anyOption): ?><p class="muted">No menu options yet. Create option groups under <a href="<?= e(url('/admin/menu?tab=groups')) ?>">Menu</a>.</p><?php endif; ?>
    <?php foreach ($groups as $group): ?>
        <?php foreach ($group['options'] as $option): ?>
            <?php $current = []; foreach ($optionIngredients[(int) $option['id']] ?? [] as $row) { $current[(int) $row['stock_item_id']] = (int) $row['quantity_milli']; } ?>
            <details id="option-<?= (int) $option['id'] ?>" <?= $current !== [] ? 'open' : '' ?>>
                <summary><strong><?= e($group['name']) ?>: <?= e($option['name']) ?></strong> <span class="muted">— <?= e(count($current)) ?> ingredient<?= count($current) === 1 ? '' : 's' ?></span></summary>
                <form method="post" action="<?= e(url('/admin/stock/options/' . $option['id'])) ?>" class="stack-small">
                    <?= csrf_field() ?>
                    <div class="form-grid grid-2">
                    <?php foreach ($items as $stockItem): ?>
                        <div class="field"><label><?= e($stockItem['name']) ?> (<?= e($stockItem['unit']) ?>)
                            <input type="number" name="ingredients[<?= (int) $stockItem['id'] ?>]" step="0.001" min="0"
                                   value="<?= isset($current[(int) $stockItem['id']]) ? e($qtyInput($current[(int) $stockItem['id']])) : '' ?>" placeholder="0"></label></div>
                    <?php endforeach; ?>
                    </div>
                    <button class="btn btn--primary btn--small">Save ingredients for <?= e($option['name']) ?></button>
                </form>
            </details>
        <?php endforeach; ?>
    <?php endforeach; ?>
</section>

<section class="card stack" id="stock-movements">
    <h2>Recent movements</h2>
    <?php if ($movements === []): ?><p class="muted">No stock movements yet.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>When</th><th>Item</th><th>Type</th><th class="num">Quantity</th><th class="num">Balance after</th><th>Reason / order</th><th>By</th></tr></thead>
        <tbody>
        <?php foreach ($movements as $movement): ?>
            <tr>
                <td><?= e(\App\Core\Clock::format($movement['created_at'])) ?></td>
                <td><?= e($movement['stock_name']) ?></td>
                <td><?= e(ucfirst(str_replace('_', ' ', (string) $movement['type']))) ?></td>
                <td class="num"><?= (int) $movement['quantity_milli'] > 0 ? '+' : '' ?><?= e($qty((int) $movement['quantity_milli'], (string) $movement['unit'])) ?></td>
                <td class="num"><?= e($qty((int) $movement['balance_after_milli'], (string) $movement['unit'])) ?></td>
                <td><?= e($movement['reason'] ?? '') ?><?= !empty($movement['order_number']) ? ' · Order ' . e($movement['order_number']) : '' ?></td>
                <td><?= e($movement['user_name'] ?? 'System') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<section class="card stack" id="stock-import">
    <h2>Import stock items (CSV)</h2>
    <p class="muted">Columns: <code>name,unit,on_hand,low_threshold,perishable</code> — the same shape as the export. Existing names are skipped.</p>
    <form method="post" action="<?= e(url('/admin/stock/import')) ?>" enctype="multipart/form-data" class="stack-small">
        <?= csrf_field() ?>
        <div class="field"><label for="csv-file">CSV file</label><input type="file" id="csv-file" name="csv_file" accept=".csv,text/csv"></div>
        <div class="field"><label for="csv-text">…or paste CSV text</label>
            <textarea id="csv-text" name="csv_text" rows="4" placeholder="name,unit,on_hand,low_threshold,perishable&#10;Milk,litre,20,5,yes"></textarea></div>
        <button class="btn btn--primary">Import stock items</button>
    </form>
</section>
