<?php
/** Admin payments: filters, totals equal to the rows shown, one click to the order. */
$payments = $payments ?? [];
$totals = $totals ?? ['paid_total' => 0, 'pending_total' => 0, 'row_count' => 0];
$filters = $filters ?? [];
?>
<div class="page-head">
    <div><h1>Payments</h1><p class="muted">Totals below are the sum of the rows these filters show. Pending-verification payments are resolved by the background job once the gateway answers.</p></div>
    <div class="page-actions"><a class="btn btn--secondary" href="<?= e(url('/admin/orders')) ?>">Live orders</a></div>
</div>

<?php if (($verify ?? []) !== []): ?>
    <?= partial('partials/payments-to-verify', ['verify' => $verify, 'verifyBase' => '/admin']) ?>
<?php endif; ?>

<form class="filter-form" method="get" action="<?= e(url('/admin/payments')) ?>">
    <div class="field"><label for="p-status">Status</label>
        <select id="p-status" name="status"><option value="">All statuses</option>
            <?php foreach (['pending', 'pending_verification', 'paid', 'failed'] as $status): ?><option value="<?= e($status) ?>" <?= selected(($filters['status'] ?? '') === $status) ?>><?= e(status_label($status)) ?></option><?php endforeach; ?>
        </select></div>
    <div class="field"><label for="p-method">Method</label>
        <select id="p-method" name="method"><option value="">All methods</option>
            <?php foreach (['card', 'cash', 'bank_transfer', 'wallet', 'jazzcash', 'easypaisa'] as $method): ?><option value="<?= e($method) ?>" <?= selected(($filters['method'] ?? '') === $method) ?>><?= e(payment_method_label($method)) ?></option><?php endforeach; ?>
        </select></div>
    <div class="field"><label for="p-date">Date</label>
        <input id="p-date" type="date" name="date" value="<?= e($filters['date'] ?? '') ?>"></div>
    <div class="field"><label for="p-q">Search</label>
        <input id="p-q" type="search" name="q" value="<?= e($filters['q'] ?? '') ?>" placeholder="Order, customer, reference…"></div>
    <button class="btn btn--primary btn--small">Apply filters</button>
    <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/payments')) ?>">Clear</a>
</form>

<div class="stat-grid">
    <div class="stat-card"><span class="stat-label">Paid total (shown)</span>
        <span class="stat-value"><?= e(money($totals['paid_total'])) ?></span></div>
    <div class="stat-card"><span class="stat-label">Pending total (shown)</span>
        <span class="stat-value"><?= e(money($totals['pending_total'])) ?></span></div>
    <div class="stat-card"><span class="stat-label">Rows</span>
        <span class="stat-value"><?= e($totals['row_count']) ?></span></div>
</div>

<?php if ($payments === []): ?>
    <div class="empty"><p>No payments match these filters.</p></div>
<?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Order / purpose</th><th>Customer</th><th>Method</th><th>Status</th><th class="num">Amount</th><th>Received / confirmed by</th><th>When</th></tr></thead>
        <tbody>
        <?php foreach ($payments as $payment): ?>
            <tr>
                <td><?php if (!empty($payment['order_public_id'])): ?>
                    <a href="<?= e(url('/admin/orders/' . $payment['order_public_id'])) ?>"><strong><?= e($payment['number']) ?></strong></a>
                    <br><span class="muted"><?= e(status_label($payment['order_status'])) ?><?= $payment['table_number'] ? ' · Table ' . e($payment['table_number']) : '' ?></span>
                    <?php else: ?><strong>Wallet top-up</strong><br><span class="muted">No order</span><?php endif; ?>
                    <?php if (!empty($payment['shift_id'])): ?><br><span class="muted">Shift #<?= e($payment['shift_id']) ?></span><?php endif; ?></td>
                <td><?= e($payment['customer_name'] ?? (($payment['purpose'] ?? 'order') === 'wallet_topup' ? 'Wallet customer' : 'Walk-in')) ?></td>
                <td><?= e(payment_method_label($payment['method'])) ?>
                    <?php if (($payment['confirmation_type'] ?? '') === 'manual'): ?><br><span class="badge badge--amber">Manual confirmation</span><?php endif; ?></td>
                <td><?= status_badge($payment['status']) ?></td>
                <td class="num"><?= e(money($payment['amount_paisa'])) ?>
                    <?php if ($payment['amount_received_paisa'] !== null): ?><br><span class="muted">Received <?= e(money($payment['amount_received_paisa'])) ?>, change <?= e(money($payment['change_due_paisa'])) ?></span><?php endif; ?></td>
                <td><?= e($payment['confirmed_by_name'] ?? $payment['gateway_reference'] ?? '—') ?>
                    <?php if (!empty($payment['gateway_reference']) && !empty($payment['confirmed_by_name'])): ?><br><span class="muted"><?= e($payment['gateway_reference']) ?></span><?php endif; ?>
                    <?php if (!empty($payment['reason'])): ?><br><span class="muted"><?= e($payment['reason']) ?></span><?php endif; ?></td>
                <td><?= e(\App\Core\Clock::format($payment['confirmed_at'] ?? $payment['created_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
