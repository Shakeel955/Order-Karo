<?php
/** Digital receipt for the customer app and web (English, no print styling). Expects $receipt. */
$receipt = $receipt ?? [];
$d = $receipt['data'] ?? [];
?>
<article class="digital-receipt" dir="ltr" lang="en" aria-label="Receipt <?= e($receipt['number'] ?? '') ?>">
    <header class="digital-receipt__head">
        <div class="digital-receipt__brand"><?= icon('receipt') ?><span><?= e($d['cafe_name'] ?? 'Order Karo') ?></span></div>
        <?php if (!empty($d['business_address'])): ?><p class="muted"><?= e($d['business_address']) ?></p><?php endif; ?>
        <p class="digital-receipt__paid"><?= icon('check-circle') ?> Paid · <?= e($d['payment_method_label'] ?? '') ?></p>
        <p class="digital-receipt__total"><?= e(money($d['total_paisa'] ?? 0)) ?></p>
        <p class="muted"><?= e($d['date_time'] ?? '') ?></p>
    </header>
    <dl class="digital-receipt__meta">
        <div><dt>Receipt</dt><dd><?= e($receipt['number'] ?? '') ?></dd></div>
        <div><dt>Order</dt><dd><?= e($d['order_number'] ?? '') ?></dd></div>
        <div><dt>For</dt><dd><?= e($d['customer_name'] ?? '') ?></dd></div>
        <div><dt>Served</dt><dd><?= !empty($d['table_number']) ? 'Table ' . e($d['table_number']) : 'Counter pickup' ?></dd></div>
        <?php if (!empty($d['gateway_reference'])): ?><div><dt>Reference</dt><dd><?= e($d['gateway_reference']) ?></dd></div><?php endif; ?>
    </dl>
    <ul class="digital-receipt__items">
        <?php foreach ($d['items'] ?? [] as $item): ?>
            <li>
                <span class="digital-receipt__qty"><?= e($item['quantity']) ?>×</span>
                <span class="digital-receipt__name"><?= e($item['name']) ?>
                    <?php foreach ($item['options'] ?? [] as $o): ?><small><?= e($o['group_name']) ?>: <?= e($o['option_name']) ?></small><?php endforeach; ?>
                </span>
                <span class="digital-receipt__amt"><?= e(money($item['line_total_paisa'])) ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
    <?= partial('partials/pricing-breakdown', ['pricing' => $d, 'english' => true]) ?>
    <?php if (!empty($d['footer'])): ?><p class="digital-receipt__foot"><?= e($d['footer']) ?></p><?php endif; ?>
</article>
