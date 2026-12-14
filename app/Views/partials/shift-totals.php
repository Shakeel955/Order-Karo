<?php
/** Shift totals table. Expects $shift, $totals. */
$shift = $shift ?? [];
$totals = $totals ?? [];
?>
<div class="pricing-breakdown">
    <div class="row-between pricing-row"><span>Opening float</span><span><?= e(money($totals['opening_float_paisa'] ?? $shift['opening_float_paisa'] ?? 0)) ?></span></div>
    <div class="row-between pricing-row"><span>Cash payments</span><span><?= e(money($totals['cash_payments_paisa'] ?? 0)) ?></span></div>
    <div class="row-between pricing-row"><span>Cash wallet top-ups</span><span><?= e(money($totals['cash_topups_paisa'] ?? 0)) ?></span></div>
    <div class="row-between pricing-row"><span>Cash refunds</span><span>−<?= e(money($totals['cash_refunds_paisa'] ?? 0)) ?></span></div>
    <div class="divider"></div>
    <div class="row-between pricing-row pricing-row--total"><strong>Expected cash</strong><strong><?= e(money($totals['expected_cash_paisa'] ?? 0)) ?></strong></div>
    <?php if (($shift['counted_cash_paisa'] ?? null) !== null): ?>
        <div class="row-between pricing-row"><span>Counted cash</span><span><?= e(money($shift['counted_cash_paisa'])) ?></span></div>
        <div class="row-between pricing-row"><span>Difference</span><strong><?= e(money($shift['difference_paisa'] ?? 0)) ?><?= !empty($shift['flagged']) ? ' (flagged)' : '' ?></strong></div>
    <?php endif; ?>
    <div class="row-between pricing-row"><span>Orders paid</span><span><?= e($totals['order_count'] ?? 0) ?></span></div>
    <div class="row-between pricing-row"><span>Refunds</span><span><?= e($totals['refund_count'] ?? 0) ?></span></div>
</div>
<?php if (($totals['by_method'] ?? []) !== []): ?>
    <h3>Payments by method</h3>
    <?php foreach ($totals['by_method'] as $row): ?>
        <div class="row-between pricing-row">
            <span><?= e(payment_method_label($row['method'])) ?> · <?= e($row['payments']) ?></span>
            <span><?= e(money($row['total_paisa'])) ?></span>
        </div>
    <?php endforeach; ?>
<?php endif; ?>
