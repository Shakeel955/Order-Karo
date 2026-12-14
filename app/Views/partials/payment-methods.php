<?php
/**
 * Enabled payment methods as radio rows.
 * Expects: $methods, $selectedMethod, $walletBalance, $totalPaisa, $isPreorder (bool).
 */
$methods = $methods ?? [];
$selectedMethod = $selectedMethod ?? '';
$walletBalance = $walletBalance ?? null;
$totalPaisa = (int) ($totalPaisa ?? 0);
$isPreorder = !empty($isPreorder);
$hints = [
    'wallet' => __('Pay from your wallet balance'),
    'jazzcash' => __('Pay with JazzCash'),
    'easypaisa' => __('Pay with Easypaisa'),
    'card' => __('Confirmed straight away'),
    'cash' => __('Pay before it is made'),
    'bank_transfer' => __('Confirmed by the cafe'),
];
$firstEnabled = null;
foreach ($methods as $method) {
    if (!($isPreorder && $method['code'] === 'cash')) {
        $firstEnabled = $method['code'];
        break;
    }
}
if ($selectedMethod === '' || ($isPreorder && $selectedMethod === 'cash')) {
    $selectedMethod = $firstEnabled ?? '';
}
?>
<?php if ($methods === []): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> <?= e(__('No payment method is switched on right now. Please ask at the counter.')) ?></p>
<?php endif; ?>
<?php foreach ($methods as $method): ?>
    <?php
    $code = (string) $method['code'];
    $disabled = $isPreorder && $code === 'cash';
    $shortfall = $code === 'wallet' && $walletBalance !== null && $totalPaisa > 0
        ? max(0, $totalPaisa - (int) $walletBalance) : 0;
    ?>
    <label class="option-row<?= $disabled ? ' is-disabled' : '' ?>">
        <input type="radio" name="payment_method" value="<?= e($code) ?>"
               data-payment-method="<?= e($code) ?>"
               <?= checked($selectedMethod === $code) ?> <?= $disabled ? 'disabled' : '' ?>>
        <span><?= e(__($method['name'])) ?>
            <?php if ($code === 'wallet' && $walletBalance !== null): ?>
                <span class="muted">· <?= e(__('Balance')) ?>: <?= e(money($walletBalance)) ?></span>
            <?php endif; ?>
        </span>
        <span class="muted">
            <?php if ($disabled): ?>
                <?= e(__('Not allowed for pre-orders')) ?>
            <?php elseif ($shortfall > 0): ?>
                <?= e(__('Short by')) ?> <?= e(money($shortfall)) ?>
            <?php else: ?>
                <?= e($hints[$code] ?? '') ?>
            <?php endif; ?>
        </span>
    </label>
    <?php if ($shortfall > 0): ?>
        <p class="muted"><a href="<?= e(url('/wallet')) ?>"><?= e(__('Top up your wallet')) ?></a></p>
    <?php endif; ?>
<?php endforeach; ?>
