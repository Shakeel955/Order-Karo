<?php
/** Staff table board: Free, Occupied, Awaiting payment, Ready, with totals. */
$board = $board ?? [];
$areas = $areas ?? [];
$area = $area ?? '';
$isAdmin = $isAdmin ?? false;
$detail = $detail ?? [];
$detailByNumber = [];
foreach ($detail as $row) { $detailByNumber[(string) $row['number']] = $row; }
$canMerge = !$isAdmin;
$labels = ['free' => 'Free', 'occupied' => 'Occupied', 'awaiting_payment' => 'Awaiting payment', 'ready' => 'Ready'];
?>
<div data-live-reload data-interval="10000">
    <nav class="filter-row" aria-label="Areas">
        <a class="filter-chip<?= $area === '' ? ' is-active' : '' ?>" href="<?= e(url('/tables')) ?>">All areas</a>
        <?php foreach ($areas as $a): ?>
            <a class="filter-chip<?= $area === $a['name'] ? ' is-active' : '' ?>" href="<?= e(url('/tables?area=' . rawurlencode($a['name']))) ?>"><?= e($a['name']) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if ($board === []): ?><div class="empty"><p>No active tables. The Admin adds tables in Tables.</p></div><?php endif; ?>
    <div class="table-grid">
        <?php foreach ($board as $table): ?>
            <article class="table-tile table-tile--<?= e($table['state']) ?>">
                <strong>Table <?= e($table['number']) ?></strong>
                <span class="muted"><?= e($table['area'] ?? '') ?></span>
                <span class="badge badge--<?= $table['state'] === 'free' ? 'olive' : ($table['state'] === 'ready' ? 'olive' : ($table['state'] === 'awaiting_payment' ? 'amber' : 'coffee')) ?>">
                    <?= icon($table['state'] === 'free' ? 'check-circle' : 'clock') ?> <?= e($labels[$table['state']] ?? $table['state']) ?>
                </span>
                <?php if ($table['order_count'] > 0): ?>
                    <span><?= e($table['order_count']) ?> active order<?= $table['order_count'] === 1 ? '' : 's' ?> · <?= e(money($table['total_paisa'])) ?></span>
                <?php endif; ?>
                <?php foreach ($detailByNumber[(string) $table['number']]['orders'] ?? [] as $order): ?>
                    <div class="table-order">
                        <span class="row-between"><strong><?= e($order['number']) ?></strong> <?= status_badge($order['status']) ?></span>
                        <span><?= partial('partials/order-badges', ['order' => $order]) ?></span>
                        <span class="muted"><?= e($order['customer_name'] ?? 'Walk-in') ?> · <?= e($order['items_summary']) ?> · <?= e(money($order['total_paisa'])) ?></span>
                    </div>
                <?php endforeach; ?>
            </article>
        <?php endforeach; ?>
    </div>

    <?php if ($canMerge): ?>
        <section class="card stack">
            <h2>Merge tables</h2>
            <form method="post" action="<?= e(url('/counter/tables/merge')) ?>" class="inline-action-form"
                  onsubmit="return OK.confirmDialog('Merge these tables? Active orders move onto the second table.')">
                <?= csrf_field() ?>
                <label for="merge-from">From table</label>
                <select id="merge-from" name="from_table" required>
                    <option value="">Choose table</option>
                    <?php foreach ($board as $table): ?>
                        <option value="<?= e($table['number']) ?>">Table <?= e($table['number']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="merge-to">Onto table</label>
                <select id="merge-to" name="to_table" required>
                    <option value="">Choose table</option>
                    <?php foreach ($board as $table): ?>
                        <option value="<?= e($table['number']) ?>">Table <?= e($table['number']) ?></option>
                    <?php endforeach; ?>
                </select>
                <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for merging tables">
                <button class="btn btn--secondary btn--small">Merge tables</button>
                <a class="btn btn--ghost btn--small" href="<?= e(url('/counter/tables')) ?>">Counter tables</a>
            </form>
        </section>
    <?php endif; ?>
</div>
