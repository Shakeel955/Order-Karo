<?php
/** Pay by JazzCash / Easypaisa: cafe account, exact amount, then the transaction details. */
$method = (string) $payment['method'];
$label = payment_method_label($method);
$instructions = ($locale ?? 'en') === 'ur' && $details['instructions_ur'] !== '' ? $details['instructions_ur'] : $details['instructions_en'];
$submitted = $payment['status'] === 'submitted';
?>
<section class="card stack">
    <h2><?= e(__('Step 1: send the exact amount')) ?></h2>
    <p class="pay-amount"><?= e(money($payment['amount_paisa'])) ?></p>
    <dl class="pay-account">
        <div><dt><?= e(__('Pay to')) ?></dt><dd><?= e($label) ?></dd></div>
        <div><dt><?= e(__('Account name')) ?></dt><dd><?= e($details['account_name']) ?></dd></div>
        <div><dt><?= e(__('Account number')) ?></dt><dd class="pay-number"><?= e($details['account_number']) ?></dd></div>
    </dl>
    <?php if ($details['qr_key'] !== ''): ?>
        <img class="pay-qr" src="<?= e(url('/payments/qr/' . $method)) ?>" alt="<?= e(__('Cafe payment QR code')) ?>" width="200" height="200">
    <?php endif; ?>
    <?php if ($instructions !== ''): ?><p class="muted"><?= nl2br(e($instructions)) ?></p><?php endif; ?>
    <p class="muted"><?= e(__('Order')) ?> <?= e($order['number']) ?>. <?= e(__('Pay the exact amount. A different amount will be rejected.')) ?></p>
</section>

<?php if ($submitted): ?>
    <section class="card stack">
        <p class="banner banner--info" role="status"><?= icon('clock') ?> <?= e(__('Thanks. The counter is checking your payment. This page updates when it is confirmed.')) ?></p>
        <p class="muted"><?= e(__('Transaction ID')) ?>: <strong><?= e($payment['txn_id']) ?></strong></p>
        <a class="btn btn--secondary btn--block" href="<?= e(url('/orders/' . $order['public_id'])) ?>"><?= e(__('Back to my order')) ?></a>
    </section>
<?php else: ?>
    <section class="card stack">
        <h2><?= e(__('Step 2: tell us what you sent')) ?></h2>
        <form method="post" action="<?= e(url('/orders/' . $order['public_id'] . '/pay-manual')) ?>" enctype="multipart/form-data" class="stack">
            <?= csrf_field() ?>
            <div class="field">
                <label for="txn_id"><?= e(__('Transaction ID')) ?></label>
                <input type="text" id="txn_id" name="txn_id" value="<?= old('txn_id') ?>" autocomplete="off" required <?= invalid('txn_id') ?>>
                <?= error('txn_id') ?>
            </div>
            <div class="field">
                <label for="sender_number"><?= e(__('Mobile number you paid from')) ?></label>
                <input type="tel" id="sender_number" name="sender_number" value="<?= old('sender_number') ?>" placeholder="0300 1234567" autocomplete="tel" required <?= invalid('sender_number') ?>>
                <?= error('sender_number') ?>
            </div>
            <div class="field">
                <label for="screenshot"><?= e(__('Screenshot')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
                <input type="file" id="screenshot" name="screenshot" accept="image/jpeg,image/png,image/webp" <?= invalid('screenshot') ?>>
                <?= error('screenshot') ?>
            </div>
            <button class="btn btn--primary btn--block"><?= e(__('I have paid')) ?></button>
        </form>
    </section>
<?php endif; ?>
