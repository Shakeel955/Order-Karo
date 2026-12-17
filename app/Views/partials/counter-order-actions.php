<?php
/**
 * Counter actions for one order: rush, move table, refund, override-cancel, receipt.
 * Expects $order, $tables. Every form posts to a real counter route.
 */
$order = $order ?? [];
$tables = $tables ?? [];
$status = (string) ($order['status'] ?? '');
$paidStatuses = ['scheduled', 'confirmed', 'preparing'];
?>
<details class="order-actions">
    <summary class="btn btn--ghost btn--small">More actions</summary>
    <div class="order-actions-body stack-small">
        <div class="queue-actions">
            <form method="post" action="<?= e(url('/counter/orders/' . $order['id'] . '/rush')) ?>" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="rush" value="<?= !empty($order['is_rush']) ? '0' : '1' ?>">
                <button class="btn btn--secondary btn--small"><?= !empty($order['is_rush']) ? 'Remove rush' : 'Mark rush' ?></button>
            </form>
            <?php if (in_array($status, ['scheduled', 'confirmed', 'preparing', 'ready', 'completed'], true)): ?>
                <a class="btn btn--ghost btn--small" href="<?= e(url('/counter/orders/' . $order['id'] . '/receipt?format=80mm')) ?>">Receipt 80mm</a>
                <a class="btn btn--ghost btn--small" href="<?= e(url('/counter/orders/' . $order['id'] . '/receipt?format=a4')) ?>">Receipt A4</a>
            <?php endif; ?>
        </div>

        <?php if (\App\Services\OrderChangeService::staffCanAdd($order)): ?>
            <a class="btn btn--secondary btn--small" href="<?= e(url('/counter/orders/' . $order['id'] . '/add-items')) ?>">Add items to this order</a>
        <?php endif; ?>

        <form method="post" action="<?= e(url('/counter/orders/' . $order['id'] . '/move-table')) ?>" class="inline-action-form">
            <?= csrf_field() ?>
            <label for="move-table-<?= e($order['id']) ?>">Move to table</label>
            <select id="move-table-<?= e($order['id']) ?>" name="table_number" required>
                <option value="">Choose table</option>
                <?php foreach ($tables as $table): ?>
                    <option value="<?= e($table['number']) ?>" <?= selected(($order['table_number'] ?? '') === $table['number']) ?>>
                        Table <?= e($table['number']) ?><?= $table['area_name'] ? ' · ' . e($table['area_name']) : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for moving order <?= e($order['number']) ?>">
            <button class="btn btn--secondary btn--small">Move</button>
        </form>

        <?php if (in_array($status, $paidStatuses, true)): ?>
            <form method="post" action="<?= e(url('/counter/orders/' . $order['id'] . '/refund')) ?>" class="inline-action-form"
                  data-confirm="Issue this refund for order <?= e($order['number']) ?>?">
                <?= csrf_field() ?>
                <label for="refund-amount-<?= e($order['id']) ?>">Refund (Rs, empty = full <?= e(money($order['total_paisa'])) ?>)</label>
                <input id="refund-amount-<?= e($order['id']) ?>" name="amount" inputmode="decimal" placeholder="Full amount">
                <select name="method" aria-label="Refund method">
                    <option value="wallet" <?= empty($order['customer_user_id']) ? 'disabled' : '' ?>>Wallet<?= empty($order['customer_user_id']) ? ' (no student account)' : '' ?></option>
                    <option value="cash">Cash (open shift + PIN)</option>
                    <option value="original">Original method</option>
                </select>
                <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Refund reason">
                <input name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required
                       placeholder="PIN" aria-label="Your PIN" autocomplete="off">
                <button class="btn btn--danger btn--small">Issue refund</button>
            </form>
        <?php elseif ($status === 'ready' || $status === 'completed'): ?>
            <p class="muted">Refunds for Ready or Completed orders are Admin only.</p>
        <?php endif; ?>

        <?php if (in_array($status, ['preparing', 'ready'], true)): ?>
            <form method="post" action="<?= e(url('/counter/orders/' . $order['id'] . '/override-cancel')) ?>" class="inline-action-form"
                  data-confirm="Override-cancel order <?= e($order['number']) ?> with a full refund?">
                <?= csrf_field() ?>
                <label for="override-reason-<?= e($order['id']) ?>">Override cancel (full refund)</label>
                <input id="override-reason-<?= e($order['id']) ?>" name="reason" required maxlength="200" placeholder="Reason">
                <select name="refund_method" aria-label="Override refund method">
                    <option value="wallet" <?= empty($order['customer_user_id']) ? 'disabled' : '' ?>>Wallet<?= empty($order['customer_user_id']) ? ' (no student account)' : '' ?></option>
                    <option value="cash">Cash (open shift + PIN)</option>
                    <option value="original">Original method</option>
                </select>
                <input name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required
                       placeholder="PIN" aria-label="Your PIN" autocomplete="off">
                <button class="btn btn--danger btn--small">Override cancel</button>
            </form>
        <?php endif; ?>
    </div>
</details>
