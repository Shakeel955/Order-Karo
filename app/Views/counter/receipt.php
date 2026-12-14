<?php
/** Counter printable receipt (80mm or A4). */
$receipt = $receipt ?? [];
$order = $order ?? [];
$format = $format ?? '80mm';
?>
<main class="gateway-page receipt-page">
    <div class="no-print row-between">
        <a class="btn btn--secondary" href="<?= e(url('/counter')) ?>">← Counter queue</a>
        <span>
            <a class="btn btn--ghost btn--small<?= $format === '80mm' ? ' is-active' : '' ?>" href="<?= e(url('/counter/orders/' . $order['id'] . '/receipt?format=80mm')) ?>">80mm</a>
            <a class="btn btn--ghost btn--small<?= $format === 'a4' ? ' is-active' : '' ?>" href="<?= e(url('/counter/orders/' . $order['id'] . '/receipt?format=a4')) ?>">A4</a>
            <button type="button" class="btn btn--primary" onclick="window.print()">Print</button>
        </span>
    </div>
    <?= partial('partials/receipt-body', ['receipt' => $receipt, 'format' => $format]) ?>
</main>
