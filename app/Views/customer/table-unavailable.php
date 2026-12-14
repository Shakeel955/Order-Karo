<?php
/** Shown when a table QR/link points at a deactivated or unknown table. */
$number = $number ?? '';
$knownTable = !empty($knownTable);
?>
<section class="card stack">
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span><strong><?= e(__('You cannot order from this table right now.')) ?></strong>
        <?= $knownTable
            ? e(__('Table')) . ' ' . e($number) . ' ' . e(__('is switched off. Please choose another table or order for counter collection.'))
            : e(__('This table link is not recognised. Please check the QR code or order for counter collection.')) ?></span>
    </p>
    <a class="btn btn--primary btn--block" href="<?= e(url('/menu?mode=counter')) ?>"><?= e(__('Order for counter collection')) ?></a>
    <a class="btn btn--secondary btn--block" href="<?= e(url('/home')) ?>"><?= e(__('Go to home')) ?></a>
</section>
