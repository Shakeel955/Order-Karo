<?php
/** Reorder suggestions, peak-hour forecast, slow movers and fraud flags (P5-INS). */
$suggestions = $suggestions ?? [];
$forecast = $forecast ?? ['available' => false, 'message' => '', 'forecast' => [], 'actuals' => []];
$slowMoving = $slowMoving ?? [];
$flags = $flags ?? [];
$flagStatus = $flagStatus ?? 'new';
$suppliers = $suppliers ?? [];
$qty = static fn (int $milli, string $unit = ''): string => \App\Services\StockService::formatQty($milli, $unit);
?>
<div class="page-head">
    <div><h1>Insights</h1><p class="muted">Reorder help, forecasts, slow movers and fraud flags for review. Flags never block anything by themselves.</p></div>
    <div class="page-actions">
        <form method="post" action="<?= e(url('/admin/insights/fraud/scan')) ?>" class="inline-form">
            <?= csrf_field() ?><button class="btn btn--primary">Run fraud scan now</button>
        </form>
    </div>
</div>

<section class="card stack" id="reorder">
    <h2>Reorder suggestions</h2>
    <?php if ($suggestions === []): ?><div class="empty"><?= icon('check-circle') ?><p>Nothing needs reordering right now.</p></div>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Item</th><th class="num">On hand</th><th class="num">Daily use</th><th class="num">Days left</th><th class="num">Suggested order</th><th class="num">Last unit cost</th><th>Draft PO</th></tr></thead>
        <tbody>
        <?php foreach ($suggestions as $suggestion): ?>
            <tr>
                <td><strong><?= e($suggestion['name']) ?></strong></td>
                <td class="num"><?= e($qty((int) $suggestion['on_hand_milli'], (string) $suggestion['unit'])) ?></td>
                <td class="num"><?= e($qty((int) $suggestion['daily_use_milli'], (string) $suggestion['unit'])) ?></td>
                <td class="num"><?= $suggestion['days_left'] === null ? '—' : e($suggestion['days_left']) ?></td>
                <td class="num"><?= e($qty((int) $suggestion['suggested_milli'], (string) $suggestion['unit'])) ?></td>
                <td class="num"><?= e(money($suggestion['last_unit_cost_paisa'])) ?></td>
                <td>
                    <form method="post" action="<?= e(url('/admin/insights/reorder/draft-po')) ?>" class="stack-small">
                        <?= csrf_field() ?>
                        <input type="hidden" name="stock_item_id" value="<?= (int) $suggestion['stock_item_id'] ?>">
                        <div class="field"><label>Supplier
                            <select name="supplier_id" required>
                                <option value="">Choose</option>
                                <?php foreach ($suppliers as $supplier): ?><option value="<?= (int) $supplier['id'] ?>"><?= e($supplier['name']) ?></option><?php endforeach; ?>
                            </select></label></div>
                        <button class="btn btn--secondary btn--small">Create draft PO</button>
                    </form>
                    <?php if ($suppliers === []): ?><p class="muted">Add a supplier under <a href="<?= e(url('/admin/purchasing')) ?>">Purchasing</a> first.</p><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<section class="card stack" id="forecast">
    <h2>Peak-hour forecast</h2>
    <?php if (empty($forecast['available'])): ?>
        <p class="muted"><?= e($forecast['message'] ?? 'The forecast is not available yet.') ?></p>
    <?php else: ?>
        <?php foreach ($forecast['forecast'] as $day): ?>
            <div class="row-between">
                <span><strong><?= e($day['day']) ?> <?= e($day['date']) ?></strong></span>
                <span>Expected <?= e($day['expected_orders']) ?> orders · peak <?= e(sprintf('%02d:00', (int) $day['peak_hour'])) ?></span>
            </div>
            <p class="muted">
            <?php foreach ($day['hours'] as $hour => $expected): ?>
                <?php if ((float) $expected > 0): ?><?= e(sprintf('%02d:00', (int) $hour)) ?>: <?= e($expected) ?> · <?php endif; ?>
            <?php endforeach; ?>
            </p>
        <?php endforeach; ?>
        <h3>Forecast against actual (last 3 days)</h3>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Date</th><th class="num">Forecast orders</th><th class="num">Actual orders</th></tr></thead>
            <tbody>
            <?php foreach ($forecast['actuals'] as $row): ?>
                <tr><td><?= e($row['day']) ?> <?= e($row['date']) ?></td><td class="num"><?= e($row['forecast_orders']) ?></td><td class="num"><?= e($row['actual_orders']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</section>

<section class="card stack" id="slow-moving">
    <h2>Slow-moving items</h2>
    <?php if ($slowMoving === []): ?><p class="muted">Nothing is slow-moving by the current settings.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Item</th><th>Category</th><th class="num">Price</th><th class="num">Sold in period</th><th>Suggestion</th></tr></thead>
        <tbody>
        <?php foreach ($slowMoving as $item): ?>
            <tr><td><strong><?= e($item['name']) ?></strong></td><td><?= e($item['category_name']) ?></td>
            <td class="num"><?= e(money($item['price_paisa'])) ?></td><td class="num"><?= e($item['sold']) ?></td>
            <td><?= e($item['suggestion']) ?> <a href="<?= e(url('/admin/promotions')) ?>">Promotions</a></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<section class="card stack" id="fraud-flags">
    <h2>Fraud flags</h2>
    <div class="filter-row">
        <?php foreach (['new' => 'New', 'reviewed' => 'Reviewed', 'dismissed' => 'Dismissed', 'all' => 'All'] as $key => $label): ?>
            <a class="filter-chip<?= $flagStatus === $key ? ' is-active' : '' ?>" href="<?= e(url('/admin/insights?flag_status=' . $key)) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
    <?php if ($flags === []): ?><div class="empty"><?= icon('shield') ?><p>No <?= e($flagStatus === 'all' ? '' : $flagStatus . ' ') ?>fraud flags.</p></div>
    <?php else: ?>
    <div class="stack">
    <?php foreach ($flags as $flag): ?>
        <div class="stack-small">
            <div class="row-between">
                <strong><?= e(ucfirst(str_replace('_', ' ', (string) $flag['rule_key']))) ?><?= !empty($flag['subject_name']) ? ' · ' . e($flag['subject_name']) : '' ?></strong>
                <?= status_badge($flag['status']) ?>
            </div>
            <p><?= e($flag['detail']) ?></p>
            <p class="muted">Raised <?= e(\App\Core\Clock::format($flag['created_at'])) ?>
            <?php if (!empty($flag['reviewed_at'])): ?>· <?= e(ucfirst((string) $flag['status'])) ?> by <?= e($flag['reviewed_by_name'] ?? 'Admin') ?>, <?= e(\App\Core\Clock::format($flag['reviewed_at'])) ?><?= !empty($flag['note']) ? ' · ' . e($flag['note']) : '' ?><?php endif; ?></p>
            <?php if ($flag['status'] === 'new'): ?>
            <form method="post" action="<?= e(url('/admin/insights/fraud/' . $flag['id'] . '/review')) ?>" class="form-grid grid-2">
                <?= csrf_field() ?>
                <div class="field"><label>Decision
                    <select name="status"><option value="reviewed">Reviewed — looked into it</option><option value="dismissed">Dismissed — not a problem</option></select></label></div>
                <div class="field"><label>Note <input type="text" name="note" maxlength="300"></label></div>
                <div><button class="btn btn--primary btn--small">Save review</button></div>
            </form>
            <?php endif; ?>
        </div>
        <div class="divider"></div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
