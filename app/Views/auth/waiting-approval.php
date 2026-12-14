<?php /** Waiting for Admin approval (P1-AUTH-13). */ ?>
<section class="card auth-card">
    <h2><?= icon('clock') ?> Waiting for approval</h2>
    <p><?= e(__('Your account was created, and the Admin still needs to approve it. This page updates when you reload.')) ?></p>
    <p class="field-hint"><?= e(__('You will be able to order once your account is approved.')) ?></p>
    <form method="post" action="<?= e(url('/sign-out')) ?>">
        <?= csrf_field() ?>
        <button class="btn btn--secondary btn--block"><?= e(__('Sign out')) ?></button>
    </form>
</section>
