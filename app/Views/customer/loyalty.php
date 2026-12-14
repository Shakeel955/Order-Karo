<?php
/** Loyalty points: balance, how redemption works, history. */
$balance = (int) ($balance ?? 0);
$history = $history ?? [];
$block = max(1, (int) setting('loyalty_redeem_points'));
$value = (int) setting('loyalty_redeem_value_paisa');
$perPoint = max(1, (int) setting('loyalty_rupees_per_point'));
?>
<section class="card stack">
    <h2><?= e(__('Your points')) ?></h2>
    <p class="big-amount"><?= e($balance) ?> <?= e(__('points')) ?></p>
    <p class="muted">
        <?= e(__('You earn 1 point for every')) ?> Rs <?= e($perPoint) ?> <?= e(__('spent on a completed order.')) ?>
        <?= e($block) ?> <?= e(__('points give')) ?> <?= e(money($value)) ?> <?= e(__('off at checkout.')) ?>
    </p>
    <?php if ($balance >= $block): ?>
        <p class="chip chip--olive"><?= icon('check-circle') ?> <?= e(__('You can redeem points at checkout.')) ?></p>
    <?php else: ?>
        <p class="muted"><?= e(__('You need')) ?> <?= e($block - $balance) ?> <?= e(__('more points for a discount.')) ?></p>
    <?php endif; ?>
    <a class="btn btn--primary btn--block" href="<?= e(url('/menu')) ?>"><?= e(__('Browse the menu')) ?></a>
</section>
<section class="card stack-small">
    <h2><?= e(__('History')) ?></h2>
    <?php if ($history === []): ?><p class="muted"><?= e(__('No points yet. Completed orders earn points.')) ?></p><?php endif; ?>
    <?php foreach ($history as $entry): ?>
        <div class="row-between statement-row">
            <span>
                <strong><?= e(__(ucfirst(str_replace('_', ' ', (string) $entry['type'])))) ?></strong>
                <?php if (!empty($entry['order_number'])): ?> · <?= e(__('Order')) ?> <?= e($entry['order_number']) ?><?php endif; ?>
                <br><span class="muted"><?= e($entry['reason'] ?? '') ?> · <?= e(\App\Core\Clock::format($entry['created_at'])) ?><?php if (!empty($entry['expires_at'])): ?> · <?= e(__('Expires')) ?> <?= e(\App\Core\Clock::date($entry['expires_at'])) ?><?php endif; ?></span>
            </span>
            <span class="statement-amount">
                <strong class="<?= (int) $entry['points'] < 0 ? 'amount-out' : 'amount-in' ?>"><?= (int) $entry['points'] > 0 ? '+' : '' ?><?= e($entry['points']) ?></strong>
                <br><span class="muted"><?= e(__('Balance')) ?> <?= e($entry['balance_after']) ?></span>
            </span>
        </div>
    <?php endforeach; ?>
</section>
