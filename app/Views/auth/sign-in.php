<?php
/** Sign in: identifier + password, OTP option, Google, links to sign-up and forgot password (P1-AUTH-12). */
$otpEnabled = $otpEnabled ?? false;
$googleEnabled = $googleEnabled ?? false;
$formError = \App\Core\View::errors();
?>
<section class="card auth-card">
    <header class="auth-card__header">
        <p><?= e(__('Welcome back')) ?></p>
        <h2><?= e(__('Sign in to Order Karo')) ?></h2>
        <span><?= e(__('Use your account to browse the menu and manage your orders.')) ?></span>
    </header>
    <form method="post" action="<?= e(url('/sign-in')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="field">
            <label for="identifier"><?= e(__('Username, student ID, email or phone')) ?></label>
            <input type="text" id="identifier" name="identifier" inputmode="text" autocomplete="username"
                   placeholder="<?= e(__('Staff: username. Students: student ID')) ?>" value="<?= old('identifier') ?>" <?= invalid('identifier') ?>
                   <?= isset($formError['identifier']) ? 'aria-invalid="true" aria-describedby="identifier-error"' : '' ?>>
            <?= error('identifier') ?>
        </div>
        <div class="field">
            <label for="password"><?= e(__('Password')) ?></label>
            <div class="password-wrap">
                <input type="password" id="password" name="password" autocomplete="current-password" <?= invalid('password') ?>
                       <?= isset($formError['password']) ? 'aria-invalid="true" aria-describedby="password-error"' : '' ?>>
                <button type="button" class="password-toggle" data-toggle-password="password" aria-pressed="false"><?= e(__('Show')) ?></button>
            </div>
            <?= error('password') ?>
            <p class="field-hint"><a href="<?= e(url('/forgot-password')) ?>"><?= e(__('Forgot password?')) ?></a></p>
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Sign in')) ?></button>
    </form>
    <div class="divider" role="separator"><span>or</span></div>
    <?php if ($otpEnabled): ?>
        <form method="post" action="<?= e(url('/sign-in/otp')) ?>" class="stack-small">
            <?= csrf_field() ?>
            <div class="field">
                <label for="otp-identifier"><?= e(__('Mobile number for a sign-in code')) ?></label>
                <input type="tel" id="otp-identifier" name="identifier" inputmode="tel" autocomplete="tel"
                       placeholder="e.g. 0300 1234567" value="<?= old('identifier') ?>">
            </div>
            <button class="btn btn--secondary btn--block"><?= e(__('Text me a code')) ?></button>
            <p class="field-hint"><?= e(__('We text a 6-digit code to your verified mobile number.')) ?></p>
        </form>
    <?php endif; ?>
    <?php if ($googleEnabled): ?>
        <div class="divider" role="separator"><span>or</span></div>
        <a class="btn btn--google btn--block" href="<?= e(url('/auth/google')) ?>">
            <svg class="icon" viewBox="0 0 48 48" aria-hidden="true"><use href="<?= e(asset('img/icons.svg')) ?>#google"></use></svg>
            Sign in with Google
        </a>
    <?php endif; ?>
    <p class="field-hint"><a href="<?= e(url('/privacy')) ?>"><?= e(__('Privacy')) ?></a> · <a href="<?= e(url('/terms')) ?>"><?= e(__('Terms')) ?></a></p>
    <p class="auth-switch"><?= e(__('New to Order Karo?')) ?> <a href="<?= e(url('/sign-up')) ?>"><?= e(__('Create an account')) ?></a></p>
</section>
