<?php
/** Customer receipt: printable, stays in English. */
$receipt = $receipt ?? [];
$order = $order ?? [];
?>
<section class="card stack no-print">
    <div class="row-between">
        <h2><?= e(__('Receipt')) ?> <?= e($receipt['number'] ?? '') ?></h2>
        <?= status_badge($order['status'] ?? '') ?>
    </div>
    <p class="muted"><?= e(__('Receipts are printed in English.')) ?></p>
    <div class="row-between">
        <button type="button" class="btn btn--primary" onclick="window.print()"><?= e(__('Print receipt')) ?></button>
        <a class="btn btn--secondary" href="<?= e(url('/orders/' . ($order['public_id'] ?? ''))) ?>"><?= e(__('Back to order')) ?></a>
    </div>
</section>
<?= partial('partials/receipt-body', ['receipt' => $receipt, 'format' => 'a4']) ?>
