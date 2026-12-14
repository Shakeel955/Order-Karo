<?php
/** Set a new password at first sign-in (P1-AUTH-05). */
$firstTime = $firstTime ?? true;
$errors = \App\Core\View::errors();
?>
<section class="card auth-card">
    <h2><?= e(__('Set your new password')) ?></h2>
    <?php if ($firstTime): ?><p><?= e(__('Your account was created by the Admin with a temporary password. Choose your own to continue.')) ?></p><?php endif; ?>
    <form method="post" action="<?= e(url('/change-password')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="field">
            <label for="password"><?= e(__('New password')) ?></label>
            <input type="password" id="password" name="password" autocomplete="new-password" <?= invalid('password') ?>>
            <?= error('password') ?>
            <p class="field-hint"><?= e(__('At least 8 characters, with letters and digits. Not the same as your ID.')) ?></p>
        </div>
        <div class="field">
            <label for="password_confirmation"><?= e(__('Repeat the new password')) ?></label>
            <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" <?= invalid('password_confirmation') ?>>
            <?= error('password_confirmation') ?>
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Save and continue')) ?></button>
    </form>
</section>
