<?php
/** Customer receipt: a digital receipt you read on screen. It is also emailed when the order is confirmed. */
$receipt = $receipt ?? [];
$order = $order ?? [];
?>
<section class="stack">
    <?= partial('partials/receipt-digital', ['receipt' => $receipt]) ?>
    <form method="post" action="<?= e(url('/orders/' . ($order['public_id'] ?? '') . '/receipt/email')) ?>">
        <?= csrf_field() ?>
        <button class="btn btn--primary btn--block"><?= e(__('Email me this receipt')) ?></button>
    </form>
    <a class="btn btn--secondary btn--block" href="<?= e(url('/orders/' . ($order['public_id'] ?? ''))) ?>"><?= e(__('Back to order')) ?></a>
</section>
