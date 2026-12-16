<?php
/** Take cash: find by order number, amount received, change due. Underpayment refused. */
$orderNumber = $orderNumber ?? '';
$order = $order ?? null;
$queue = $queue ?? [];
$cashToday = $cashToday ?? ['count' => 0, 'total_paisa' => 0, 'payments' => []];
$shift = $shift ?? null;
$hasPin = !empty($hasPin);
$pinWindowValid = !empty($pinWindowValid);
$pinLocked = !empty($pinLocked);
$cashBlocked = $shift === null || !$hasPin || $pinLocked;
?>
<?php if ($shift === null): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span><strong>Open your shift first.</strong> Cash can only be taken during an open shift.
        <a href="<?= e(url('/counter/shift')) ?>">Open shift</a></span></p>
<?php endif; ?>
<?php if (!$hasPin): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span><strong>Set your PIN first</strong>, then take cash.
        <a href="<?= e(url('/counter/shift')) ?>">Set PIN</a></span></p>
<?php elseif ($pinLocked): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span>PIN entry is locked after too many wrong PINs. Ask Admin if you need help.</span></p>
<?php elseif (!$pinWindowValid): ?>
    <p class="banner banner--info" role="status"><?= icon('clock') ?>
        <span>Enter your PIN to accept cash. It stays valid for <?= e(setting('pin_window_minutes')) ?> minutes.</span></p>
<?php endif; ?>
<div class="counter-builder">
    <section class="stack">
        <form class="search-form" method="get" action="<?= e(url('/counter/cash')) ?>">
            <label for="order-number">Order number</label>
            <input id="order-number" name="order" value="<?= e($orderNumber) ?>" placeholder="A-042" autocomplete="off">
            <button class="btn btn--secondary btn--small">Find order</button>
        </form>

        <?php if ($orderNumber !== '' && $order === null): ?>
            <div class="empty"><?= icon('alert-circle') ?><p>No unpaid order <?= e($orderNumber) ?> found. Check the number, or pick from the list.</p></div>
        <?php endif; ?>

        <?php if ($order !== null): ?>
            <?php $o = $order['order']; ?>
            <section class="card stack">
                <div class="row-between"><h2>Order <?= e($o['number']) ?></h2><?= status_badge($o['status']) ?></div>
                <p class="muted"><?= e($o['customer_name'] ?? 'Walk-in') ?><?= $o['table_number'] ? ' · Table ' . e($o['table_number']) : ' · Counter' ?> · <?= e(payment_method_label($o['payment_method'])) ?></p>
                <?php foreach ($order['items'] as $item): ?>
                    <div class="row-between"><span><?= e($item['quantity']) ?> × <?= e($item['name']) ?></span><span><?= e(money($item['line_total_paisa'])) ?></span></div>
                <?php endforeach; ?>
                <div class="divider"></div>
                <div class="row-between"><span>Amount due</span><strong id="amount-due" data-paisa="<?= e($o['total_paisa']) ?>"><?= e(money($o['total_paisa'])) ?></strong></div>
                <form method="post" action="<?= e(url('/api/counter/orders/' . $o['id'] . '/cash')) ?>" class="stack-small">
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="amount_received">Cash received (Rs)</label>
                        <input id="amount_received" name="amount_received" inputmode="decimal" required placeholder="500">
                    </div>
                    <?php if (!$pinWindowValid): ?>
                        <div class="field">
                            <label for="cash-pin">Your PIN</label>
                            <input id="cash-pin" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="off">
                        </div>
                    <?php else: ?>
                        <p class="muted"><?= icon('check-circle') ?> PIN verified for this window.</p>
                    <?php endif; ?>
                    <p id="change-due" role="status"></p>
                    <button class="btn btn--primary btn--block" id="confirm-cash" <?= $cashBlocked ? 'disabled' : '' ?>>Confirm cash received</button>
                    <?php if ($cashBlocked): ?><p class="muted">Fix the shift/PIN point above first.</p><?php endif; ?>
                </form>
            </section>
            <script nonce="<?= e(csp_nonce()) ?>">
            (function () {
                var due = parseInt(document.getElementById('amount-due').dataset.paisa, 10);
                var input = document.getElementById('amount_received');
                var out = document.getElementById('change-due');
                var button = document.getElementById('confirm-cash');
                function fmt(p) { return 'Rs ' + (p / 100).toLocaleString('en-PK', {maximumFractionDigits: p % 100 ? 2 : 0}); }
                input.addEventListener('input', function () {
                    var received = Math.round((parseFloat(input.value) || 0) * 100);
                    if (!input.value) { out.textContent = ''; button.disabled = false; return; }
                    if (received < due) {
                        out.textContent = 'Not enough: ' + fmt(due - received) + ' more needed.';
                        button.disabled = true;
                    } else {
                        out.textContent = 'Change due: ' + fmt(received - due);
                        button.disabled = false;
                    }
                });
            })();
            </script>
        <?php endif; ?>

        <h2 class="section-title">Awaiting payment</h2>
        <?php if ($queue === []): ?><div class="empty"><p>No orders waiting for payment.</p></div><?php endif; ?>
        <div class="queue-list">
            <?php foreach ($queue as $queued): ?>
                <article class="queue-row card">
                    <span class="queue-number"><?= e($queued['number']) ?></span>
                    <div class="queue-main">
                        <div class="row-between"><strong><?= e($queued['customer_name'] ?? 'Walk-in') ?></strong><strong><?= e(money($queued['total_paisa'])) ?></strong></div>
                        <p class="muted"><?= e($queued['items_summary']) ?> · <?= e(ago($queued['placed_at'])) ?></p>
                        <a class="btn btn--primary btn--small" href="<?= e(url('/counter/cash?order=' . $queued['number'])) ?>">Take cash</a>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>

    <aside class="card stack" aria-label="Your cash today">
        <h2>Your cash today</h2>
        <div class="row-between"><span><?= e($cashToday['count']) ?> payment<?= (int) $cashToday['count'] === 1 ? '' : 's' ?></span><strong><?= e(money($cashToday['total_paisa'])) ?></strong></div>
        <?php foreach ($cashToday['rows'] ?? [] as $payment): ?>
            <div class="row-between">
                <span>Order <?= e($payment['number']) ?> · <?= e(\App\Core\Clock::time($payment['confirmed_at'])) ?></span>
                <span><?= e(money($payment['amount_paisa'])) ?></span>
            </div>
        <?php endforeach; ?>
        <?php if (($cashToday['rows'] ?? []) === []): ?><p class="muted">No cash taken yet today.</p><?php endif; ?>
        <div class="divider"></div>
        <a class="btn btn--secondary btn--block" href="<?= e(url('/counter/shift')) ?>">Cash wallet top-up / shift</a>
    </aside>
</div>
