<?php
/** Counter queue: awaiting payment and Ready, oldest first. Live via polling. */
$queue = $queue ?? [];
$messages = $messages ?? [];
$handover = $handover ?? [];
$reports = $reports ?? [];
$cashToday = $cashToday ?? ['count' => 0, 'total_paisa' => 0];
$awaiting = array_filter($queue, fn ($o) => in_array($o['status'], ['placed', 'awaiting_payment'], true));
$scheduled = array_filter($queue, fn ($o) => $o['status'] === 'scheduled');
$ready = array_filter($queue, fn ($o) => $o['status'] === 'ready');
$shift = $shift ?? null;
$hasPin = !empty($hasPin);
$tables = $tables ?? [];
?>
<div data-live-reload data-interval="10000">
    <?= partial('partials/staff-banners', ['messages' => $messages, 'handover' => $handover, 'acknowledgePath' => '/counter/acknowledge']) ?>

    <?php if (($verify ?? []) !== []): ?>
        <?= partial('partials/payments-to-verify', ['verify' => $verify, 'verifyBase' => '/counter']) ?>
    <?php endif; ?>

    <?php foreach ($reports as $report): ?>
        <div class="banner banner--message"><?= icon('alert-circle') ?>
            <span>Kitchen cannot make <strong><?= e($report['item_name']) ?></strong>: <?= e($report['reason']) ?>
            <span class="muted">· <?= e($report['reported_by_name']) ?>, <?= e(\App\Core\Clock::time($report['created_at'])) ?></span></span>
        </div>
    <?php endforeach; ?>

    <?php if ($shift === null): ?>
        <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
            <span><strong>No open shift.</strong> Cash can only be taken during an open shift.
            <a href="<?= e(url('/counter/shift')) ?>">Open your shift</a></span></p>
    <?php endif; ?>
    <?php if (!$hasPin): ?>
        <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
            <span><strong>Set your PIN</strong> before taking cash, refunds or overrides.
            <a href="<?= e(url('/counter/shift')) ?>">Set PIN</a></span></p>
    <?php endif; ?>

    <div class="row-between">
        <p class="muted">Your cash today: <strong><?= e(money($cashToday['total_paisa'])) ?></strong> from <?= e($cashToday['count']) ?> payment<?= (int) $cashToday['count'] === 1 ? '' : 's' ?></p>
        <span>
            <a class="btn btn--primary" href="<?= e(url('/counter/orders/new')) ?>">New walk-in order</a>
            <a class="btn btn--secondary" href="<?= e(url('/counter/cash')) ?>">Take cash</a>
            <a class="btn btn--secondary" href="<?= e(url('/counter/tables')) ?>">Tables</a>
            <a class="btn btn--secondary" href="<?= e(url('/counter/shift')) ?>">Shift &amp; PIN</a>
            <a class="btn btn--secondary" href="<?= e(url('/counter/offline')) ?>">Offline</a>
        </span>
    </div>

    <h2 class="section-title">Awaiting payment <span class="count-bubble"><?= count($awaiting) ?></span></h2>
    <?php if ($awaiting === []): ?><div class="empty"><p>No orders waiting for payment.</p></div><?php endif; ?>
    <div class="queue-list">
        <?php foreach ($awaiting as $order): ?>
            <article class="queue-row card">
                <span class="queue-number"><?= e($order['number']) ?></span>
                <div class="queue-main">
                    <div class="row-between">
                        <strong><?= e($order['customer_name'] ?? 'Walk-in') ?><?= $order['table_number'] ? ' · Table ' . e($order['table_number']) : ' · Counter' ?></strong>
                        <?= status_badge($order['status']) ?>
                    </div>
                    <p><?= partial('partials/order-badges', ['order' => $order]) ?></p>
                    <p class="muted"><?= e($order['items_summary']) ?></p>
                    <p class="muted"><?= e(payment_method_label($order['payment_method'])) ?> · <?= e(ago($order['placed_at'])) ?> · <?= e(money($order['total_paisa'])) ?></p>
                    <div class="queue-actions">
                        <a class="btn btn--primary btn--small" href="<?= e(url('/counter/cash?order=' . $order['number'])) ?>">Take cash</a>
                        <form method="post" action="<?= e(url('/api/counter/orders/' . $order['id'] . '/call')) ?>" class="inline-form call-form">
                            <?= csrf_field() ?><input type="hidden" name="reason" value="Customer is waiting at the counter">
                            <button class="btn btn--secondary btn--small">Call kitchen</button>
                        </form>
                        <form method="post" action="<?= e(url('/api/counter/orders/' . $order['id'] . '/notes')) ?>" class="inline-form note-form">
                            <?= csrf_field() ?>
                            <label class="visually-hidden" for="note-<?= e($order['id']) ?>">Internal note for order <?= e($order['number']) ?></label>
                            <input id="note-<?= e($order['id']) ?>" name="note" maxlength="300" placeholder="Internal note" required>
                            <button class="btn btn--ghost btn--small">Add note</button>
                        </form>
                    </div>
                    <?= partial('partials/counter-order-actions', ['order' => $order, 'tables' => $tables]) ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <h2 class="section-title">Scheduled pre-orders <span class="count-bubble"><?= count($scheduled) ?></span></h2>
    <?php if ($scheduled === []): ?><div class="empty"><p>No scheduled pre-orders.</p></div><?php endif; ?>
    <div class="queue-list">
        <?php foreach ($scheduled as $order): ?>
            <article class="queue-row card">
                <span class="queue-number"><?= e($order['number']) ?></span>
                <div class="queue-main">
                    <div class="row-between">
                        <strong><?= e($order['customer_name'] ?? 'Walk-in') ?><?= $order['table_number'] ? ' · Table ' . e($order['table_number']) : ' · Counter' ?></strong>
                        <?= status_badge($order['status']) ?>
                    </div>
                    <p><?= partial('partials/order-badges', ['order' => $order]) ?></p>
                    <p class="muted"><?= e($order['items_summary']) ?></p>
                    <p class="muted">Pickup <?= e(\App\Core\Clock::format($order['scheduled_for'])) ?> · Paid by <?= e(payment_method_label($order['payment_method'])) ?> · <?= e(money($order['total_paisa'])) ?></p>
                    <?= partial('partials/counter-order-actions', ['order' => $order, 'tables' => $tables]) ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <h2 class="section-title">Ready to hand over <span class="count-bubble"><?= count($ready) ?></span></h2>
    <?php if ($ready === []): ?><div class="empty"><p>Nothing ready yet.</p></div><?php endif; ?>
    <div class="queue-list">
        <?php foreach ($ready as $order): ?>
            <article class="queue-row card">
                <span class="queue-number"><?= e($order['number']) ?></span>
                <div class="queue-main">
                    <div class="row-between">
                        <strong><?= e($order['customer_name'] ?? 'Walk-in') ?><?= $order['table_number'] ? ' · Table ' . e($order['table_number']) : ' · Counter' ?></strong>
                        <?= status_badge($order['status']) ?>
                    </div>
                    <p><?= partial('partials/order-badges', ['order' => $order]) ?></p>
                    <p class="muted"><?= e($order['items_summary']) ?></p>
                    <p class="muted">Ready <?= e(ago($order['ready_at'] ?? $order['placed_at'])) ?> · <?= e(money($order['total_paisa'])) ?></p>
                    <form method="post" action="<?= e(url('/api/counter/orders/' . $order['id'] . '/complete')) ?>" class="inline-form">
                        <?= csrf_field() ?><button class="btn btn--primary btn--small">Handed over — complete</button>
                    </form>
                    <?= partial('partials/counter-order-actions', ['order' => $order, 'tables' => $tables]) ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>

    <?= partial('partials/staff-comms', ['messagePath' => '/counter/messages', 'handoverPath' => '/counter/handover', 'otherScreen' => 'kitchen', 'ownAudience' => 'counter']) ?>
</div>
