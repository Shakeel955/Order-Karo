<?php /** Second step: 6-digit authenticator code or a recovery code. */ ?>
<section class="card auth-card">
    <h1><?= e(__('Two-step verification')) ?></h1>
    <p class="field-hint"><?= e(__('Enter the 6-digit code from your authenticator app, or one of your recovery codes.')) ?></p>
    <form method="post" action="<?= e(url('/two-factor')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="field">
            <label for="code"><?= e(__('Code')) ?></label>
            <input type="text" id="code" name="code" inputmode="text" autocomplete="one-time-code" autofocus required>
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Verify')) ?></button>
    </form>
    <form method="post" action="<?= e(url('/two-factor/cancel')) ?>">
        <?= csrf_field() ?>
        <button class="btn btn--ghost btn--block"><?= e(__('Cancel and sign out')) ?></button>
    </form>
</section>
