<?php
/** Admin live orders: filters combine; the list refreshes every 2 seconds. */
$orders = $orders ?? [];
$filters = $filters ?? [];
$tables = $tables ?? [];
$staff = $staff ?? [];
$statuses = ['scheduled', 'placed', 'awaiting_payment', 'confirmed', 'preparing', 'ready', 'completed', 'cancelled', 'refunded'];
?>
<div class="page-head">
    <div><h1>Live orders</h1><p class="muted">Updates within 2 seconds. Filters combine.</p></div>
    <div class="page-actions"><a class="btn btn--secondary" href="<?= e(url('/admin/payments')) ?>">Payments</a></div>
</div>

<form class="filter-form" method="get" action="<?= e(url('/admin/orders')) ?>">
    <div class="field"><label for="f-status">Status</label>
        <select id="f-status" name="status"><option value="">All statuses</option>
            <?php foreach ($statuses as $status): ?><option value="<?= e($status) ?>" <?= selected(($filters['status'] ?? '') === $status) ?>><?= e(status_label($status)) ?></option><?php endforeach; ?>
        </select></div>
    <div class="field"><label for="f-channel">Channel</label>
        <select id="f-channel" name="channel"><option value="">All channels</option>
            <option value="app" <?= selected(($filters['channel'] ?? '') === 'app') ?>>App / table</option>
            <option value="counter" <?= selected(($filters['channel'] ?? '') === 'counter') ?>>Counter</option>
        </select></div>
    <div class="field"><label for="f-method">Payment method</label>
        <select id="f-method" name="payment_method"><option value="">All methods</option>
            <?php foreach (['card', 'cash', 'bank_transfer', 'wallet', 'jazzcash', 'easypaisa'] as $method): ?><option value="<?= e($method) ?>" <?= selected(($filters['payment_method'] ?? '') === $method) ?>><?= e(payment_method_label($method)) ?></option><?php endforeach; ?>
        </select></div>
    <div class="field"><label for="f-payment">Payment</label>
        <select id="f-payment" name="payment"><option value="">Any payment state</option>
            <option value="paid" <?= selected(($filters['payment'] ?? '') === 'paid') ?>>Paid</option>
            <option value="pending" <?= selected(($filters['payment'] ?? '') === 'pending') ?>>Awaiting payment</option>
            <option value="failed" <?= selected(($filters['payment'] ?? '') === 'failed') ?>>Failed, not paid</option>
        </select></div>
    <div class="field"><label for="f-table">Table</label>
        <select id="f-table" name="table"><option value="">All tables</option>
            <?php foreach ($tables as $table): ?><option value="<?= e($table['number']) ?>" <?= selected(($filters['table'] ?? '') === $table['number']) ?>>Table <?= e($table['number']) ?></option><?php endforeach; ?>
        </select></div>
    <div class="field"><label for="f-date">Date</label>
        <input id="f-date" type="date" name="date" value="<?= e($filters['date'] ?? '') ?>"></div>
    <div class="field"><label for="f-staff">Staff member</label>
        <select id="f-staff" name="staff"><option value="">All staff</option>
            <?php foreach ($staff as $member): ?><option value="<?= e($member['id']) ?>" <?= selected((string) ($filters['staff'] ?? '') === (string) $member['id']) ?>><?= e($member['full_name']) ?></option><?php endforeach; ?>
        </select></div>
    <div class="field"><label for="f-customer">Customer</label>
        <input id="f-customer" name="customer" value="<?= e($filters['customer'] ?? '') ?>" placeholder="Name or student ID"></div>
    <div class="field"><label for="f-q">Search</label>
        <input id="f-q" type="search" name="q" value="<?= e($filters['q'] ?? '') ?>" placeholder="Order number, item…"></div>
    <button class="btn btn--primary btn--small">Apply filters</button>
    <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/orders')) ?>">Clear</a>
</form>

<div data-live-reload data-interval="2000">
    <?php if ($orders === []): ?>
        <div class="empty"><p>No orders match these filters.</p></div>
    <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Order</th><th>Status</th><th>Customer</th><th>Where</th><th>Items</th><th>Payment</th><th class="num">Total</th><th>Placed</th></tr></thead>
            <tbody>
            <?php foreach ($orders as $order): ?>
                <tr>
                    <td><a href="<?= e(url('/admin/orders/' . $order['public_id'])) ?>"><strong><?= e($order['number']) ?></strong></a>
                        <?php if (!empty($order['manual_confirmation'])): ?><span class="badge badge--amber"><?= icon('alert-circle') ?> Manual confirmation</span><?php endif; ?>
                        <?php if (!empty($order['is_rush'])): ?><span class="badge badge--terracotta"><?= icon('flame') ?> Rush</span><?php endif; ?>
                        <?php if (!empty($order['is_preorder'])): ?><span class="badge badge--slate"><?= icon('clock') ?> Pre-order</span><?php endif; ?>
                        <?php if (!empty($order['group_id'])): ?><span class="badge badge--coffee"><?= icon('users') ?> Group</span><?php endif; ?>
                        <?php if (!empty($order['stock_problem'])): ?><span class="badge badge--terracotta"><?= icon('alert-circle') ?> Stock problem</span><?php endif; ?></td>
                    <td><?= status_badge($order['status']) ?></td>
                    <td><?= e($order['customer_name'] ?? 'Walk-in') ?><?php if (!empty($order['student_id'])): ?><br><span class="muted"><?= e($order['student_id']) ?></span><?php endif; ?></td>
                    <td><?= $order['table_number'] ? 'Table ' . e($order['table_number']) : 'Counter' ?><br><span class="muted"><?= e(channel_label($order['channel'])) ?></span></td>
                    <td><?= e($order['items_summary']) ?></td>
                    <td><?= e(payment_method_label($order['payment_method'])) ?><br><?= status_badge($order['latest_payment_status'] ?? 'pending') ?></td>
                    <td class="num"><?= e(money($order['total_paisa'])) ?></td>
                    <td><?= e(\App\Core\Clock::time($order['placed_at'])) ?><br><span class="muted"><?= e(ago($order['placed_at'])) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    <?php endif; ?>
</div>
