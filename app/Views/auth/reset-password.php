<?php
/** Step 3: set the new password. */
$resetId = $resetId ?? null;
$token = $token ?? '';
$errors = \App\Core\View::errors();
?>
<section class="card auth-card">
    <p class="chip chip--coffee"><?= icon('clock') ?> Step 3 of 3</p>
    <form method="post" action="<?= e(url('/reset-password')) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="token" value="<?= e($token) ?>">
        <div class="field">
            <label for="password"><?= e(__('New password')) ?></label>
            <input type="password" id="password" name="password" autocomplete="new-password" <?= invalid('password') ?>>
            <?= error('password') ?>
            <p class="field-hint"><?= e(__('At least 8 characters, with letters and digits.')) ?></p>
        </div>
        <div class="field">
            <label for="password_confirmation"><?= e(__('Repeat the new password')) ?></label>
            <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" <?= invalid('password_confirmation') ?>>
            <?= error('password_confirmation') ?>
        </div>
        <button class="btn btn--primary btn--block" <?= $token === '' ? 'disabled' : '' ?>><?= e(__('Save new password')) ?></button>
        <?php if ($token === ''): ?><p class="field-hint">Verify a code first — start at <a href="<?= e(url('/forgot-password')) ?>">forgot password</a>.</p><?php endif; ?>
    </form>
</section>
