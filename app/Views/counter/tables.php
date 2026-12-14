<?php
/** Counter table board: active orders, totals, merge, per-order actions. */
$board = $board ?? [];
$tables = $tables ?? [];
?>
<div data-live-reload data-interval="10000">
    <div class="row-between">
        <p class="muted">Active orders and totals per table. <a href="<?= e(url('/tables')) ?>">Simple table board</a></p>
        <a class="btn btn--primary btn--small" href="<?= e(url('/counter/orders/new')) ?>">New walk-in order</a>
    </div>

    <section class="card stack">
        <h2>Merge tables</h2>
        <form method="post" action="<?= e(url('/counter/tables/merge')) ?>" class="inline-action-form"
              onsubmit="return OK.confirmDialog('Merge these tables? Active orders move onto the second table.')">
            <?= csrf_field() ?>
            <label for="merge-from">From table</label>
            <select id="merge-from" name="from_table" required>
                <option value="">Choose table</option>
                <?php foreach ($tables as $table): ?>
                    <option value="<?= e($table['number']) ?>">Table <?= e($table['number']) ?><?= $table['area_name'] ? ' · ' . e($table['area_name']) : '' ?></option>
                <?php endforeach; ?>
            </select>
            <label for="merge-to">Onto table</label>
            <select id="merge-to" name="to_table" required>
                <option value="">Choose table</option>
                <?php foreach ($tables as $table): ?>
                    <option value="<?= e($table['number']) ?>">Table <?= e($table['number']) ?><?= $table['area_name'] ? ' · ' . e($table['area_name']) : '' ?></option>
                <?php endforeach; ?>
            </select>
            <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for merging tables">
            <button class="btn btn--secondary btn--small">Merge tables</button>
        </form>
    </section>

    <?php if ($board === []): ?><div class="empty"><p>No active tables. The Admin adds tables in Tables.</p></div><?php endif; ?>
    <div class="table-board-grid">
        <?php foreach ($board as $table): ?>
            <article class="card stack-small table-board-card<?= $table['occupied'] ? ' is-occupied' : '' ?>">
                <div class="row-between">
                    <strong>Table <?= e($table['number']) ?></strong>
                    <span class="badge <?= $table['occupied'] ? 'badge--coffee' : 'badge--olive' ?>">
                        <?= $table['occupied'] ? 'Occupied' : 'Free' ?>
                    </span>
                </div>
                <p class="muted"><?= e($table['area_name'] ?? '') ?><?php if ($table['occupied']): ?> · <?= count($table['orders']) ?> active order<?= count($table['orders']) === 1 ? '' : 's' ?> · <strong><?= e(money($table['active_total_paisa'])) ?></strong><?php endif; ?></p>
                <?php foreach ($table['orders'] as $order): ?>
                    <div class="table-order">
                        <div class="row-between">
                            <strong><?= e($order['number']) ?></strong>
                            <?= status_badge($order['status']) ?>
                        </div>
                        <p><?= partial('partials/order-badges', ['order' => $order]) ?></p>
                        <p class="muted"><?= e($order['customer_name'] ?? 'Walk-in') ?> · <?= e($order['items_summary']) ?></p>
                        <p class="muted"><?= e(payment_method_label($order['payment_method'])) ?> · <?= e(ago($order['placed_at'])) ?> · <?= e(money($order['total_paisa'])) ?></p>
                        <?php if (in_array($order['status'], ['placed', 'awaiting_payment'], true)): ?>
                            <a class="btn btn--primary btn--small" href="<?= e(url('/counter/cash?order=' . $order['number'])) ?>">Take cash</a>
                        <?php endif; ?>
                        <?= partial('partials/counter-order-actions', ['order' => $order, 'tables' => $tables]) ?>
                    </div>
                <?php endforeach; ?>
            </article>
        <?php endforeach; ?>
    </div>
</div>
