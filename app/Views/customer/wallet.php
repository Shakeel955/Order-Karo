<?php
/** Wallet: balance, online top-up, statement. */
$balance = (int) ($balance ?? 0);
$statement = $statement ?? [];
$loyaltyPoints = (int) ($loyaltyPoints ?? 0);
$methods = array_values(array_filter(
    $methods ?? [],
    fn ($m) => (int) $m['is_enabled'] === 1 && in_array($m['code'], ['card', 'jazzcash', 'easypaisa'], true)
));
$min = (int) setting('wallet_topup_min_paisa');
$max = (int) setting('wallet_topup_max_paisa');
?>
<section class="card stack">
    <div class="row-between">
        <div>
            <h2><?= e(__('Wallet balance')) ?></h2>
            <p class="big-amount"><?= e(money($balance)) ?></p>
        </div>
        <a class="btn btn--secondary btn--small" href="<?= e(url('/loyalty')) ?>"><?= e(__('Loyalty points')) ?>: <?= e($loyaltyPoints) ?></a>
    </div>
    <p class="muted"><?= e(__('Pay for orders and group shares from your wallet. Cash top-ups are taken at the counter.')) ?></p>
</section>

<section class="card stack">
    <h2><?= e(__('Top up online')) ?></h2>
    <?php if ($methods === []): ?>
        <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> <?= e(__('Online top-up is switched off right now. Please top up in cash at the counter.')) ?></p>
    <?php else: ?>
        <form method="post" action="<?= e(url('/wallet/top-up')) ?>" class="stack">
            <?= csrf_field() ?>
            <div class="field">
                <label for="topup-amount"><?= e(__('Amount (Rs)')) ?></label>
                <input id="topup-amount" name="amount" inputmode="decimal" required
                       min="<?= e($min / 100) ?>" <?= $max > 0 ? 'max="' . e($max / 100) . '"' : '' ?>
                       placeholder="<?= e($min / 100) ?>">
                <p class="field-hint"><?= e(__('Between')) ?> <?= e(money($min)) ?><?= $max > 0 ? ' ' . e(__('and')) . ' ' . e(money($max)) : '' ?>.</p>
            </div>
            <fieldset class="option-group">
                <legend><?= e(__('Pay with')) ?></legend>
                <?php foreach ($methods as $i => $method): ?>
                    <label class="option-row">
                        <input type="radio" name="method" value="<?= e($method['code']) ?>" <?= checked($i === 0) ?>>
                        <span><?= e(__($method['name'])) ?></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>
            <button class="btn btn--primary btn--block"><?= e(__('Top up wallet')) ?></button>
        </form>
    <?php endif; ?>
</section>

<section class="card stack-small">
    <h2><?= e(__('Statement')) ?></h2>
    <?php if ($statement === []): ?>
        <p class="muted"><?= e(__('No wallet activity yet.')) ?></p>
    <?php endif; ?>
    <?php foreach ($statement as $entry): ?>
        <div class="row-between statement-row">
            <span>
                <strong><?= e(__(ucfirst(str_replace('_', ' ', (string) $entry['type'])))) ?></strong>
                <?php if (!empty($entry['order_number'])): ?> · <?= e(__('Order')) ?> <?= e($entry['order_number']) ?><?php endif; ?>
                <br><span class="muted"><?= e($entry['reason'] ?? '') ?> · <?= e(\App\Core\Clock::format($entry['created_at'])) ?></span>
            </span>
            <span class="statement-amount">
                <strong class="<?= (int) $entry['amount_paisa'] < 0 ? 'amount-out' : 'amount-in' ?>">
                    <?= (int) $entry['amount_paisa'] < 0 ? '−' : '+' ?><?= e(money(abs((int) $entry['amount_paisa']))) ?>
                </strong>
                <br><span class="muted"><?= e(__('Balance')) ?> <?= e(money($entry['balance_after_paisa'])) ?></span>
            </span>
        </div>
    <?php endforeach; ?>
</section>
