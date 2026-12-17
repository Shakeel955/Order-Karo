<?php
/** Admin order detail: items, payment history, timeline, notes, actions. */
$order = $order ?? [];
$items = $items ?? [];
$payments = $payments ?? [];
$history = $history ?? [];
$notes = $notes ?? [];
$callAlert = $callAlert ?? null;
$paid = $paid ?? null;
$refunds = $refunds ?? [];
$receipt = $receipt ?? null;
$feedback = $feedback ?? null;
$tables = $tables ?? [];
$totalRefunded = array_sum(array_map(fn (array $r) => $r['status'] === 'completed' ? (int) $r['amount_paisa'] : 0, $refunds));
$awaiting = in_array($order['status'], ['placed', 'awaiting_payment'], true);
?>
<div class="page-head">
    <div>
        <h1>Order <?= e($order['number']) ?> <?= status_badge($order['status']) ?></h1>
        <p class="muted"><?= e($order['customer_name'] ?? 'Walk-in') ?> · <?= $order['table_number'] ? 'Table ' . e($order['table_number']) : 'Counter' ?>
        · <?= e(channel_label($order['channel'])) ?> · Placed <?= e(\App\Core\Clock::format($order['placed_at'])) ?>
        <?php if (!empty($order['manual_confirmation'])): ?> · <span class="badge badge--amber"><?= icon('alert-circle') ?> Manual confirmation</span><?php endif; ?>
        <?php if (!empty($order['is_rush'])): ?> · <span class="badge badge--terracotta"><?= icon('flame') ?> Rush</span><?php endif; ?>
        <?php if (!empty($order['is_preorder'])): ?> · <span class="badge badge--slate"><?= icon('clock') ?> Pre-order<?= !empty($order['scheduled_for']) ? ' for ' . e(\App\Core\Clock::format($order['scheduled_for'])) : '' ?></span><?php endif; ?>
        <?php if (!empty($order['group_id'])): ?> · <span class="badge badge--coffee"><?= icon('users') ?> Group order</span><?php endif; ?>
        <?php if (!empty($order['stock_problem'])): ?> · <span class="badge badge--terracotta"><?= icon('alert-circle') ?> Stock problem</span><?php endif; ?>
        <?php if ((int) ($order['refunded_paisa'] ?? 0) > 0): ?> · <span class="badge badge--slate">Refunded <?= e(money($order['refunded_paisa'])) ?></span><?php endif; ?></p>
    </div>
    <div class="page-actions">
        <?php if (\App\Services\OrderChangeService::staffCanAdd($order)): ?><a class="btn btn--secondary" href="<?= e(url('/admin/orders/' . $order['public_id'] . '/add-items')) ?>">Add items</a><?php endif; ?>
        <a class="btn btn--secondary" href="<?= e(url('/admin/orders/' . $order['public_id'] . '/receipt')) ?>">Receipt</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/orders')) ?>">All orders</a>
    </div>
</div>

<?php if ($callAlert !== null): ?>
    <div class="banner banner--call" role="alert"><?= icon('bell') ?> <span>Kitchen call open: <?= e($callAlert['reason']) ?></span></div>
<?php endif; ?>
<?php if (!empty($order['stock_problem'])): ?>
    <div class="banner banner--call" role="alert"><?= icon('alert-circle') ?> <span>Stock problem: this order was confirmed without enough stock for every line. Check <a href="<?= e(url('/admin/stock')) ?>">Stock</a> before preparing.</span></div>
<?php endif; ?>
<?php if (!empty($order['customer_note'])): ?><p class="muted">Customer note: <?= e($order['customer_note']) ?></p><?php endif; ?>
<?php if ($order['status'] === 'cancelled'): ?><p>Cancelled<?= $order['cancel_reason'] ? ': ' . e($order['cancel_reason']) : '' ?>. Payment history below is kept.</p><?php endif; ?>

<div class="admin-panels with-side">
    <div class="stack">
        <section class="card stack-small">
            <h2>Items</h2>
            <?php foreach ($items as $item): ?>
                <div class="row-between">
                    <span><?= e($item['quantity']) ?> × <?= e($item['name']) ?>
                        <span class="source-tag"><?= $item['fulfilment_source'] === 'inventory' ? 'Inventory' : 'Kitchen' ?></span></span>
                    <span><?= status_badge($item['status']) ?> <?= e(money($item['line_total_paisa'])) ?></span>
                </div>
                <?php foreach ($item['options'] as $option): ?>
                    <p class="muted"><?= e($option['group_name']) ?>: <?= e($option['option_name']) ?><?= (int) $option['price_add_on_paisa'] > 0 ? ' (+' . e(money($option['price_add_on_paisa'])) . ')' : '' ?></p>
                <?php endforeach; ?>
                <?php if (!empty($item['combo_snapshot'])): ?>
                    <?php foreach (json_decode((string) $item['combo_snapshot'], true) ?: [] as $component): ?>
                        <p class="muted"><?= e($component['quantity'] ?? 1) ?> × <?= e($component['name'] ?? '') ?> (combo)</p>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if (!empty($item['note'])): ?><p class="muted">Note: <?= e($item['note']) ?></p><?php endif; ?>
            <?php endforeach; ?>
            <div class="divider"></div>
            <div class="row-between"><span>Subtotal</span><span><?= e(money($order['subtotal_paisa'] ?? 0)) ?></span></div>
            <?php if ((int) ($order['happy_hour_discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Happy hour discount</span><span>− <?= e(money($order['happy_hour_discount_paisa'])) ?></span></div><?php endif; ?>
            <?php if ((int) ($order['account_discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Account discount</span><span>− <?= e(money($order['account_discount_paisa'])) ?></span></div><?php endif; ?>
            <?php if ((int) ($order['promo_discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Promo discount</span><span>− <?= e(money($order['promo_discount_paisa'])) ?></span></div><?php endif; ?>
            <?php if ((int) ($order['loyalty_discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Loyalty discount</span><span>− <?= e(money($order['loyalty_discount_paisa'])) ?></span></div><?php endif; ?>
            <?php if ((int) ($order['discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Total discount</span><span>− <?= e(money($order['discount_paisa'])) ?></span></div><?php endif; ?>
            <?php if ((int) ($order['tax_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Tax<?= !empty($order['prices_include_tax']) ? ' (included)' : '' ?></span><span><?= e(money($order['tax_paisa'])) ?></span></div><?php endif; ?>
            <div class="row-between"><strong>Total</strong><strong><?= e(money($order['total_paisa'])) ?></strong></div>
            <?php if ($totalRefunded > 0): ?><div class="row-between"><span>Refunded so far</span><span><?= e(money($totalRefunded)) ?></span></div><?php endif; ?>
        </section>

        <section class="card stack-small">
            <h2>Payments</h2>
            <?php if ($payments === []): ?><p class="muted">No payment attempts yet.</p><?php endif; ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>Method</th><th>Purpose</th><th>Gateway / shift</th><th>Status</th><th class="num">Amount</th><th>Reference / confirmed by</th><th>When</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $payment): ?>
                    <tr>
                        <td><?= e(payment_method_label($payment['method'])) ?>
                            <?php if (($payment['confirmation_type'] ?? '') === 'manual'): ?><br><span class="badge badge--amber">Manual confirmation</span><?php endif; ?></td>
                        <td><?= e(ucfirst(str_replace('_', ' ', (string) ($payment['purpose'] ?? 'order')))) ?></td>
                        <td><?= e($payment['gateway'] ?? '—') ?><?= !empty($payment['shift_id']) ? '<br><span class="muted">Shift #' . e($payment['shift_id']) . '</span>' : '' ?></td>
                        <td><?= status_badge($payment['status']) ?></td>
                        <td class="num"><?= e(money($payment['amount_paisa'])) ?>
                            <?php if ($payment['amount_received_paisa'] !== null): ?><br><span class="muted">Received <?= e(money($payment['amount_received_paisa'])) ?>, change <?= e(money($payment['change_due_paisa'])) ?></span><?php endif; ?></td>
                        <td><?= e($payment['gateway_reference'] ?? $payment['confirmed_by_name'] ?? '—') ?>
                            <?php if (!empty($payment['reason'])): ?><br><span class="muted"><?= e($payment['reason']) ?></span><?php endif; ?>
                            <?php if (!empty($payment['failure_reason'])): ?><br><span class="muted"><?= e($payment['failure_reason']) ?></span><?php endif; ?></td>
                        <td><?= e(\App\Core\Clock::format($payment['confirmed_at'] ?? $payment['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>

        <section class="card stack-small">
            <h2>Refunds</h2>
            <?php if ($refunds === []): ?><p class="muted">No refunds on this order.</p>
            <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th class="num">Amount</th><th>Method</th><th>Status</th><th>Reason</th><th>Authorised by</th><th>When</th></tr></thead>
                <tbody>
                <?php foreach ($refunds as $refund): ?>
                    <tr><td class="num"><?= e(money($refund['amount_paisa'])) ?></td>
                    <td><?= e(ucfirst((string) $refund['method'])) ?></td>
                    <td><?= $refund['status'] === 'pending_approval' ? '<span class="badge badge--amber">' . icon('clock') . ' Waiting approval</span>' : status_badge($refund['status']) ?></td>
                    <td><?= e($refund['reason']) ?></td><td><?= e($refund['authorised_by_name'] ?? '—') ?></td>
                    <td><?= e(\App\Core\Clock::format($refund['completed_at'] ?? $refund['created_at'])) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
            <p class="muted">Receipt: <?php if ($receipt !== null): ?><a href="<?= e(url('/admin/orders/' . $order['public_id'] . '/receipt')) ?>"><?= e($receipt['number']) ?></a><?php else: ?>not generated yet (it appears when payment is confirmed)<?php endif; ?></p>
            <?php if ($feedback !== null): ?>
                <p>Feedback: <strong><?= e($feedback['rating']) ?>/5</strong>
                <?= !empty($feedback['is_flagged']) ? '<span class="badge badge--terracotta">' . icon('alert-circle') . ' Flagged</span>' : '' ?>
                <?= !empty($feedback['comment']) ? '· ' . e($feedback['comment']) : '' ?>
                · <a href="<?= e(url('/admin/feedback')) ?>">All feedback</a></p>
            <?php endif; ?>
        </section>

        <section class="card stack-small">
            <h2>Timeline</h2>
            <ol class="timeline-list">
                <?php foreach ($history as $entry): ?>
                    <li>
                        <strong><?= e(status_label($entry['to_status'])) ?></strong>
                        <?php if ($entry['order_item_id'] !== null): ?><span class="muted">(item)</span><?php endif; ?>
                        <span class="muted">· <?= e(\App\Core\Clock::format($entry['created_at'])) ?>
                        <?php if (!empty($entry['actor_name'])): ?>· <?= e($entry['actor_name']) ?><?php endif; ?>
                        <?php if (!empty($entry['reason'])): ?>· <?= e($entry['reason']) ?><?php endif; ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php if ($notes !== []): ?>
                <h2>Internal notes</h2>
                <?php foreach ($notes as $note): ?>
                    <p><?= icon('chat') ?> <strong><?= e($note['author_name']) ?></strong> <span class="muted"><?= e(\App\Core\Clock::format($note['created_at'])) ?></span><br><?= e($note['note']) ?></p>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
    </div>

    <aside class="card side-panel stack">
        <h2>Actions</h2>
        <?php if ($awaiting && $paid === null): ?>
            <form method="post" action="<?= e(url('/admin/orders/' . $order['public_id'] . '/confirm-payment')) ?>" class="stack-small">
                <?= csrf_field() ?>
                <h3>Confirm payment manually</h3>
                <p class="muted">For a bank transfer or cash received another way. Flagged on the order and audited.
                Above <?= e(money(\App\Core\Settings::int('approval_threshold_paisa'))) ?> a second Admin must approve it in
                <a href="<?= e(url('/admin/approvals')) ?>">Approvals</a> before it takes effect.</p>
                <div class="field"><label for="confirm-method">Method</label>
                    <select id="confirm-method" name="method">
                        <option value="bank_transfer" <?= selected($order['payment_method'] === 'bank_transfer') ?>>Bank transfer</option>
                        <option value="cash" <?= selected($order['payment_method'] === 'cash') ?>>Cash</option>
                        <option value="card" <?= selected($order['payment_method'] === 'card') ?>>Card</option>
                        <option value="jazzcash" <?= selected($order['payment_method'] === 'jazzcash') ?>>JazzCash</option>
                        <option value="easypaisa" <?= selected($order['payment_method'] === 'easypaisa') ?>>Easypaisa</option>
                        <option value="wallet" <?= selected($order['payment_method'] === 'wallet') ?>>Wallet</option>
                    </select></div>
                <div class="field"><label for="confirm-reason">Reason <span class="muted">(required)</span></label>
                    <input id="confirm-reason" name="reason" maxlength="200" required placeholder="Transfer seen in bank app, ref…"></div>
                <button class="btn btn--primary btn--block">Confirm <?= e(money($order['total_paisa'])) ?> received</button>
            </form>
            <div class="divider"></div>
        <?php endif; ?>
        <?php if ($order['status'] === 'ready'): ?>
            <form method="post" action="<?= e(url('/admin/orders/' . $order['public_id'] . '/complete')) ?>">
                <?= csrf_field() ?><button class="btn btn--primary btn--block">Mark completed</button>
            </form>
        <?php endif; ?>
        <?php if (!in_array($order['status'], ['completed', 'cancelled'], true)): ?>
            <form method="post" action="<?= e(url('/admin/orders/' . $order['public_id'] . '/cancel')) ?>" class="stack-small"
                  data-confirm="Cancel order <?= e($order['number']) ?>?<?= $paid !== null ? ' It is paid; the refund below is recorded on the order.' : '' ?>">
                <?= csrf_field() ?>
                <div class="field"><label for="cancel-reason">Cancel reason <span class="muted">(required)</span></label>
                    <input id="cancel-reason" name="reason" maxlength="200" required></div>
                <?php if ($paid !== null): ?>
                <div class="field"><label for="cancel-refund-method">Refund paid amount to</label>
                    <select id="cancel-refund-method" name="refund_method">
                        <option value="wallet">Student wallet</option>
                        <option value="original">Original payment method</option>
                    </select>
                    <p class="field-hint">Cash refunds are given at the counter by the Order Taker with their PIN.</p></div>
                <?php endif; ?>
                <button class="btn btn--danger btn--block">Cancel order</button>
            </form>
        <?php endif; ?>
        <?php if (!in_array($order['status'], ['completed', 'cancelled', 'refunded'], true)): ?>
            <div class="divider"></div>
            <form method="post" action="<?= e(url('/admin/orders/' . $order['public_id'] . '/rush')) ?>">
                <?= csrf_field() ?><input type="hidden" name="is_rush" value="<?= !empty($order['is_rush']) ? '0' : '1' ?>">
                <button class="btn btn--secondary btn--block"><?= !empty($order['is_rush']) ? 'Remove rush' : 'Mark as rush' ?></button>
            </form>
            <form method="post" action="<?= e(url('/admin/orders/' . $order['public_id'] . '/move-table')) ?>" class="stack-small">
                <?= csrf_field() ?>
                <h3>Move to another table</h3>
                <div class="field"><label for="move-table">Table</label>
                    <select id="move-table" name="table_number" required>
                        <option value="">Choose a table</option>
                        <?php foreach ($tables as $table): ?>
                            <option value="<?= e($table['number']) ?>" <?= selected((string) ($order['table_number'] ?? '') === (string) $table['number']) ?>>Table <?= e($table['number']) ?><?= !empty($table['area_name']) ? ' · ' . e($table['area_name']) : '' ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="field"><label for="move-reason">Reason <span class="muted">(required)</span></label>
                    <input id="move-reason" name="reason" maxlength="200" required></div>
                <button class="btn btn--secondary btn--block">Move order</button>
            </form>
        <?php endif; ?>
        <?php if ($paid !== null && $totalRefunded < (int) $paid['amount_paisa']): ?>
            <div class="divider"></div>
            <form method="post" action="<?= e(url('/admin/orders/' . $order['public_id'] . '/refund')) ?>" class="stack-small">
                <?= csrf_field() ?>
                <h3>Refund</h3>
                <p class="muted">Paid <?= e(money($paid['amount_paisa'])) ?>, refunded <?= e(money($totalRefunded)) ?>,
                <?= e(money((int) $paid['amount_paisa'] - $totalRefunded)) ?> can still be refunded.
                Above <?= e(money(\App\Core\Settings::int('approval_threshold_paisa'))) ?> a second Admin approves first.</p>
                <div class="field"><label for="refund-mode">Refund type</label>
                    <select id="refund-mode" name="mode">
                        <option value="full">Full remaining amount</option>
                        <option value="partial">Partial amount</option>
                        <option value="item">Selected items</option>
                    </select></div>
                <div class="field"><label for="refund-amount">Partial amount (Rs)</label>
                    <input type="text" id="refund-amount" name="amount" inputmode="decimal" placeholder="Only for partial refunds"></div>
                <fieldset class="option-group"><legend>Items (only for item refunds)</legend>
                    <?php foreach ($items as $item): ?>
                        <label class="option-row"><input type="checkbox" name="item_ids[]" value="<?= (int) $item['id'] ?>">
                        <span><?= e($item['quantity']) ?> × <?= e($item['name']) ?> — <?= e(money($item['line_total_paisa'])) ?></span></label>
                    <?php endforeach; ?>
                </fieldset>
                <div class="field"><label for="refund-method">Refund to</label>
                    <select id="refund-method" name="method">
                        <option value="wallet">Student wallet</option>
                        <option value="original">Original payment method</option>
                    </select>
                    <p class="field-hint">Cash refunds are given at the counter by the Order Taker during an open shift, with their PIN.</p></div>
                <div class="field"><label for="refund-reason">Reason <span class="muted">(required)</span></label>
                    <input id="refund-reason" name="reason" maxlength="300" required></div>
                <button class="btn btn--danger btn--block">Issue refund</button>
            </form>
        <?php endif; ?>
        <?php if ($paid !== null): ?>
            <p class="muted"><?= icon('check-circle') ?> Paid <?= e(money($paid['amount_paisa'])) ?> by <?= e(payment_method_label($paid['method'])) ?>,
            confirmed by <?= e($paid['confirmed_by_name'] ?? 'gateway') ?>, <?= e(\App\Core\Clock::format($paid['confirmed_at'])) ?>.</p>
        <?php endif; ?>
    </aside>
</div>
