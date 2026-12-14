<?php
/** Printable order receipt from the stored snapshot (P2-RCP). Receipts stay in English. */
$order = $order ?? [];
$receipt = $receipt ?? null;
$refunds = $refunds ?? [];
$data = $receipt['data'] ?? [];
?>
<div class="page-head">
    <div><h1>Receipt — order <?= e($order['number'] ?? '') ?></h1>
    <p class="muted"><?= $receipt !== null ? 'Receipt ' . e($receipt['number']) . ' · generated ' . e(\App\Core\Clock::format($receipt['created_at'])) : 'No receipt yet' ?></p></div>
    <div class="page-actions">
        <?php if ($receipt !== null): ?><button class="btn btn--primary" type="button" onclick="window.print()">Print receipt</button><?php endif; ?>
        <a class="btn btn--ghost" href="<?= e(url('/admin/orders/' . ($order['public_id'] ?? ''))) ?>">Back to order</a>
    </div>
</div>

<?php if ($receipt === null): ?>
    <div class="empty"><p>This order has no receipt yet. A receipt is generated when payment is confirmed.</p></div>
<?php else: ?>
<section class="card stack" style="max-width:560px">
    <h2><?= e($data['cafe_name'] ?? 'Order Karo') ?></h2>
    <p class="muted">Order <?= e($data['order_number'] ?? '') ?> · <?= e($data['date_time'] ?? '') ?>
    <?= !empty($data['customer_name']) ? '· ' . e($data['customer_name']) : '' ?>
    <?= !empty($data['table_number']) ? '· Table ' . e($data['table_number']) : '· Counter' ?>
    · <?= e($data['channel'] ?? '') ?>
    <?php if (!empty($data['is_preorder'])): ?>· Pre-order for <?= e($data['scheduled_for'] ?? '') ?><?php endif; ?></p>
    <div class="divider"></div>
    <?php foreach ($data['items'] ?? [] as $item): ?>
        <div class="row-between">
            <span><?= e($item['quantity']) ?> × <?= e($item['name']) ?></span>
            <span><?= e(money($item['line_total_paisa'])) ?></span>
        </div>
        <?php foreach ($item['options'] ?? [] as $option): ?>
            <p class="muted"><?= e($option['group_name']) ?>: <?= e($option['option_name']) ?><?= (int) $option['price_add_on_paisa'] > 0 ? ' (+' . e(money($option['price_add_on_paisa'])) . ')' : '' ?></p>
        <?php endforeach; ?>
        <?php foreach ($item['combo_components'] ?? [] as $component): ?>
            <p class="muted"><?= e($component['quantity'] ?? 1) ?> × <?= e($component['name'] ?? '') ?> (combo)</p>
        <?php endforeach; ?>
    <?php endforeach; ?>
    <div class="divider"></div>
    <div class="row-between"><span>Subtotal</span><span><?= e(money($data['subtotal_paisa'] ?? 0)) ?></span></div>
    <?php if ((int) ($data['happy_hour_discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Happy hour discount</span><span>− <?= e(money($data['happy_hour_discount_paisa'])) ?></span></div><?php endif; ?>
    <?php if ((int) ($data['account_discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Account discount</span><span>− <?= e(money($data['account_discount_paisa'])) ?></span></div><?php endif; ?>
    <?php if ((int) ($data['promo_discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Promo discount</span><span>− <?= e(money($data['promo_discount_paisa'])) ?></span></div><?php endif; ?>
    <?php if ((int) ($data['loyalty_discount_paisa'] ?? 0) > 0): ?><div class="row-between"><span>Loyalty discount</span><span>− <?= e(money($data['loyalty_discount_paisa'])) ?></span></div><?php endif; ?>
    <?php if ((int) ($data['discount_paisa'] ?? 0) > 0 && (int) ($data['happy_hour_discount_paisa'] ?? 0) + (int) ($data['account_discount_paisa'] ?? 0) + (int) ($data['promo_discount_paisa'] ?? 0) + (int) ($data['loyalty_discount_paisa'] ?? 0) === 0): ?>
        <div class="row-between"><span>Discount</span><span>− <?= e(money($data['discount_paisa'])) ?></span></div>
    <?php endif; ?>
    <?php if ((int) ($data['tax_paisa'] ?? 0) > 0): ?>
        <div class="row-between"><span>Tax<?= !empty($data['prices_include_tax']) ? ' (included in prices)' : '' ?></span><span><?= e(money($data['tax_paisa'])) ?></span></div>
    <?php endif; ?>
    <div class="row-between"><strong>Total</strong><strong><?= e(money($data['total_paisa'] ?? 0)) ?></strong></div>
    <div class="divider"></div>
    <p>Paid by <?= e($data['payment_method_label'] ?? payment_method_label($data['payment_method'] ?? null)) ?>
    <?php if (!empty($data['received_by'])): ?>· received by <?= e($data['received_by']) ?><?php endif; ?>
    <?php if (!empty($data['gateway_reference'])): ?>· ref <?= e($data['gateway_reference']) ?><?php endif; ?></p>
    <?php if (($data['amount_received_paisa'] ?? null) !== null): ?>
        <p class="muted">Received <?= e(money($data['amount_received_paisa'])) ?> · change <?= e(money($data['change_due_paisa'] ?? 0)) ?></p>
    <?php endif; ?>
    <?php if ($refunds !== []): ?>
        <div class="divider"></div>
        <h3>Refunds</h3>
        <?php foreach ($refunds as $refund): ?>
            <div class="row-between"><span><?= e(ucfirst((string) $refund['method'])) ?> · <?= e(status_label($refund['status'] === 'pending_approval' ? 'waiting' : $refund['status'])) ?> · <?= e($refund['reason']) ?></span>
            <span><?= e(money($refund['amount_paisa'])) ?></span></div>
        <?php endforeach; ?>
    <?php endif; ?>
    <p class="muted"><?= e($data['footer'] ?? '') ?></p>
</section>
<?php endif; ?>
