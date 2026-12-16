<?php
/**
 * Printable receipt body (English always). Expects $receipt, $format ('80mm'|'a4').
 */
$receipt = $receipt ?? [];
$data = $receipt['data'] ?? [];
$format = ($format ?? '80mm') === 'a4' ? 'a4' : '80mm';
?>
<article class="receipt-print receipt-print--<?= e($format) ?>" dir="ltr" lang="en">
    <header class="receipt-head">
        <h1><?= e($data['cafe_name'] ?? 'Order Karo') ?></h1>
        <?php if (!empty($data['business_address'])): ?><p><?= e($data['business_address']) ?></p><?php endif; ?>
        <?php if (!empty($data['ntn']) || !empty($data['strn'])): ?><p><?= !empty($data['ntn']) ? 'NTN ' . e($data['ntn']) : '' ?><?= !empty($data['ntn']) && !empty($data['strn']) ? ' · ' : '' ?><?= !empty($data['strn']) ? 'STRN ' . e($data['strn']) : '' ?></p><?php endif; ?>
        <p><?= !empty($data['strn']) ? 'Sales tax invoice' : 'Receipt' ?> <?= e($receipt['number'] ?? '') ?></p>
        <p>Order <?= e($data['order_number'] ?? '') ?> · <?= e($data['date_time'] ?? '') ?></p>
        <p><?= e($data['customer_name'] ?? '') ?><?= !empty($data['table_number']) ? ' · Table ' . e($data['table_number']) : ' · Counter' ?> · <?= e($data['channel'] ?? '') ?></p>
        <?php if (!empty($data['is_preorder']) && !empty($data['scheduled_for'])): ?>
            <p>Pre-order pickup: <?= e($data['scheduled_for']) ?></p>
        <?php endif; ?>
    </header>
    <table class="receipt-items">
        <tbody>
        <?php foreach ($data['items'] ?? [] as $item): ?>
            <tr>
                <td><?= e($item['quantity']) ?> × <?= e($item['name']) ?>
                    <?php foreach ($item['options'] ?? [] as $option): ?>
                        <br><span class="muted"><?= e($option['group_name']) ?>: <?= e($option['option_name']) ?><?= (int) $option['price_add_on_paisa'] > 0 ? ' (+' . e(money($option['price_add_on_paisa'])) . ')' : '' ?></span>
                    <?php endforeach; ?>
                    <?php foreach ($item['combo_components'] ?? [] as $component): ?>
                        <br><span class="muted">· <?= e($component['quantity'] ?? 1) ?> × <?= e($component['name'] ?? '') ?></span>
                    <?php endforeach; ?>
                </td>
                <td class="num"><?= e(money($item['line_total_paisa'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= partial('partials/pricing-breakdown', ['pricing' => $data, 'english' => true]) ?>
    <div class="receipt-payment">
        <p>Paid by <?= e($data['payment_method_label'] ?? '') ?><?= !empty($data['received_by']) ? ' · received by ' . e($data['received_by']) : '' ?></p>
        <?php if (!empty($data['gateway_reference'])): ?><p>Reference: <?= e($data['gateway_reference']) ?></p><?php endif; ?>
        <?php if (($data['amount_received_paisa'] ?? null) !== null): ?>
            <p>Cash received: <?= e(money($data['amount_received_paisa'])) ?> · Change due: <?= e(money($data['change_due_paisa'] ?? 0)) ?></p>
        <?php endif; ?>
    </div>
    <footer class="receipt-foot"><p><?= e($data['footer'] ?? '') ?></p></footer>
</article>
