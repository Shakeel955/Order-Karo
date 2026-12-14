<?php
/** Mock gateway pay page: card/JazzCash/Easypaisa + wallet top-up. No card details asked or stored. */
$attempt = $attempt ?? [];
$methodLabel = payment_method_label($attempt['method'] ?? 'card');
$isTopUp = ($attempt['purpose'] ?? 'order') === 'wallet_topup';
$status = (string) ($attempt['status'] ?? '');
$returnUrl = url('/payments/return?reference=' . rawurlencode((string) ($attempt['gateway_reference'] ?? '')));
?>
<main class="gateway-page">
    <section class="card stack gateway-card">
        <p class="chip chip--coffee"><?= icon('card') ?> <?= e(__('Mock payment gateway')) ?> · <?= e(__($methodLabel)) ?></p>
        <h1><?= e(__('Pay')) ?> <?= e(money($attempt['amount_paisa'])) ?></h1>
        <?php if ($isTopUp): ?>
            <p><?= e(__('Wallet top-up')) ?> · <?= e(__('Reference')) ?> <?= e($attempt['gateway_reference']) ?></p>
        <?php else: ?>
            <p><?= e(__('Order')) ?> <strong><?= e($attempt['number'] ?? '') ?></strong> · <?= e(__('Reference')) ?> <?= e($attempt['gateway_reference']) ?></p>
        <?php endif; ?>
        <p class="muted"><?= e(__('This is a test gateway. No real money moves and no card details are asked for.')) ?></p>

        <?php if ($status === 'pending_verification'): ?>
            <p class="banner banner--warning" role="alert"><?= icon('clock') ?>
                <span><strong><?= e(__('Payment is being verified.')) ?></strong>
                <?= e(__('Do not pay again. We will confirm the result shortly.')) ?></span></p>
            <form method="post" action="<?= e(url('/gateway/mock/pay/' . $attempt['gateway_reference'])) ?>" class="stack">
                <?= csrf_field() ?>
                <button class="btn btn--primary btn--block" name="decision" value="paid"><?= e(__('Simulate verified as paid')) ?></button>
                <button class="btn btn--danger btn--block" name="decision" value="failed"><?= e(__('Simulate verified as failed')) ?></button>
            </form>
            <a class="btn btn--ghost btn--block" href="<?= e($returnUrl) ?>"><?= $isTopUp ? e(__('Back to wallet')) : e(__('Back to your order')) ?></a>
        <?php elseif ($status !== 'pending'): ?>
            <p><?= status_badge($status) ?> <?= e(__('This payment attempt is already')) ?> <?= e(__(status_label($status))) ?>.</p>
            <a class="btn btn--primary btn--block" href="<?= e($returnUrl) ?>"><?= $isTopUp ? e(__('Back to wallet')) : e(__('Back to your order')) ?></a>
        <?php else: ?>
            <form method="post" action="<?= e(url('/gateway/mock/pay/' . $attempt['gateway_reference'])) ?>" class="stack">
                <?= csrf_field() ?>
                <button class="btn btn--primary btn--block" name="decision" value="paid">
                    <?= e(__('Pay')) ?> <?= e(money($attempt['amount_paisa'])) ?> <?= e(__('with')) ?> <?= e(__($methodLabel)) ?>
                </button>
                <button class="btn btn--danger btn--block" name="decision" value="failed"><?= e(__('Cancel payment')) ?></button>
                <button class="btn btn--ghost btn--block" name="decision" value="abandoned"><?= e(__('Leave without paying')) ?></button>
                <div class="divider"></div>
                <p class="muted"><?= e(__('Simulate a slow gateway (timeout, then verification):')) ?></p>
                <button class="btn btn--secondary btn--block" name="decision" value="timeout_paid">
                    <?= e(__('Simulate timeout, then paid')) ?>
                </button>
                <button class="btn btn--secondary btn--block" name="decision" value="timeout_failed">
                    <?= e(__('Simulate timeout, then failed')) ?>
                </button>
            </form>
        <?php endif; ?>
    </section>
</main>
