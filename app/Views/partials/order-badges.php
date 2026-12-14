<?php
/** Rush / pre-order / group / stock-problem badges for an order row. Expects $order. */
$order = $order ?? [];
?>
<?php if (!empty($order['is_rush'])): ?>
    <span class="badge badge--rush"><?= icon('flame') ?> Rush</span>
<?php endif; ?>
<?php if (!empty($order['is_preorder']) || !empty($order['scheduled_for'])): ?>
    <span class="badge badge--preorder"><?= icon('clock') ?> Pre-order<?php if (!empty($order['scheduled_for'])): ?> · pickup <?= e(\App\Core\Clock::format($order['scheduled_for'])) ?><?php endif; ?></span>
<?php endif; ?>
<?php if (!empty($order['group_id'])): ?>
    <span class="badge badge--group"><?= icon('user') ?> Group order</span>
<?php endif; ?>
<?php if (!empty($order['stock_problem'])): ?>
    <span class="badge badge--stock-problem"><?= icon('alert-circle') ?> Stock problem</span>
<?php endif; ?>
