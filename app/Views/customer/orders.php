<?php
/** Order history, newest first, with scheduled/refund badges and reorder. */
$orders = $orders ?? [];
?>
<?php if ($orders === []): ?>
    <div class="empty"><?= icon('receipt') ?><p><?= e(__('No orders yet.')) ?></p>
    <a class="btn btn--primary" href="<?= e(url('/menu')) ?>"><?= e(__('Browse the menu')) ?></a></div>
<?php else: ?>
    <div class="stack">
        <?php foreach ($orders as $order): ?>
            <section class="card order-card">
                <a class="order-card-link" href="<?= e(url('/orders/' . $order['public_id'])) ?>">
                    <div class="row-between">
                        <strong><?= e(__('Order')) ?> <?= e($order['number']) ?></strong>
                        <?= status_badge($order['status']) ?>
                    </div>
                    <p><?= partial('partials/order-badges', ['order' => $order]) ?></p>
                    <p class="muted"><?= e($order['items_summary']) ?></p>
                    <div class="row-between">
                        <span class="muted"><?= e(\App\Core\Clock::format($order['placed_at'])) ?> · <?= $order['table_number'] ? e(__('Table')) . ' ' . e($order['table_number']) : e(__('Counter')) ?><?php if (!empty($order['refunded_paisa'])): ?> · <?= e(__('Refunded')) ?> <?= e(money($order['refunded_paisa'])) ?><?php endif; ?></span>
                        <strong><?= e(money($order['total_paisa'])) ?></strong>
                    </div>
                </a>
                <form method="post" action="<?= e(url('/orders/' . $order['public_id'] . '/reorder')) ?>" class="inline-form">
                    <?= csrf_field() ?>
                    <button class="btn btn--ghost btn--small"><?= e(__('Reorder')) ?></button>
                </form>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
