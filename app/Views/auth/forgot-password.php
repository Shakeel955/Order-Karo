<?php
/** Forgot password: choose a method, enter the identifier (P1-AUTH-11). */
$errors = \App\Core\View::errors();
?>
<section class="card auth-card">
    <p class="chip chip--coffee"><?= icon('clock') ?> Step 1 of 3</p>
    <form method="post" action="<?= e(url('/forgot-password')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="option-list">
            <label class="option-row"><input type="radio" name="method" value="email_otp" <?= checked(old('method', 'email_otp') === 'email_otp') ?>><span><?= e(__('Code to my email address')) ?></span></label>
            <label class="option-row"><input type="radio" name="method" value="mobile_otp" <?= checked(old('method') === 'mobile_otp') ?>><span><?= e(__('Code to my mobile number')) ?></span></label>
            <label class="option-row"><input type="radio" name="method" value="google" <?= checked(old('method') === 'google') ?>><span><?= e(__('Google account')) ?></span></label>
            <label class="option-row"><input type="radio" name="method" value="student_id_otp" <?= checked(old('method') === 'student_id_otp') ?>><span><?= e(__('Student ID plus a code')) ?></span></label>
        </div>
        <div class="field">
            <label for="identifier"><?= e(__('Email, student ID or mobile number')) ?></label>
            <input type="text" id="identifier" name="identifier" value="<?= old('identifier') ?>" placeholder="e.g. 2024-0153" <?= invalid('identifier') ?>>
            <?= error('identifier') ?>
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Send reset code')) ?></button>
    </form>
    <p class="field-hint"><?= e(__('If the account exists, we send a code. This message is the same for every account.')) ?></p>
    <p class="auth-switch"><a href="<?= e(url('/sign-in')) ?>"><?= e(__('Back to sign in')) ?></a></p>
</section>
