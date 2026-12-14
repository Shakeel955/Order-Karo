<?php
/** Step 2: enter the code that was sent. Always offered, whether or not an account matched. */
$token = $token ?? '';
$masked = $masked ?? '';
$sent = $sent ?? false;
$resendIn = $resendIn ?? 60;
$identifier = $identifier ?? '';
$expiresIn = $expiresIn ?? 0;
$developmentCode = $developmentCode ?? '';
$method = $method ?? 'mobile_otp';
$errors = \App\Core\View::errors();
?>
<section class="card auth-card">
    <?php if ($developmentCode !== ''): ?>
        <?php if (($method ?? '') === 'email_otp'): ?>
            <p class="banner banner--warning"><strong>Development email mode:</strong>&nbsp; No real email was sent. Use test code <strong><?= e($developmentCode) ?></strong>.</p>
        <?php else: ?>
            <p class="banner banner--warning"><strong>Development SMS mode:</strong>&nbsp; No real text was sent. Use test code <strong><?= e($developmentCode) ?></strong>.</p>
        <?php endif; ?>
    <?php endif; ?>
    <p class="chip chip--coffee"><?= icon('clock') ?> Step 2 of 3</p>
    <?php if ($sent && $masked !== ''): ?>
        <p><?= e(__('Enter the 6-digit code sent to')) ?> <strong><?= e($masked) ?></strong>.</p>
    <?php elseif ($sent): ?>
        <p><?= e(__('Confirm it is you with your Google account on the next screen.')) ?></p>
    <?php else: ?>
        <p><?= e(__('If the account exists, a code was sent. Enter it below.')) ?></p>
    <?php endif; ?>
    <?php if ($sent && $method !== 'google'): ?>
        <form method="post" action="<?= e(url('/forgot-password/verify')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <div class="field">
                <label for="code"><?= e(__('6-digit code')) ?></label>
                <input type="text" id="code" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" class="code-input" <?= invalid('code') ?>>
                <?= error('code') ?>
                <p class="field-hint otp-expiry" data-seconds="<?= (int) $expiresIn ?>"><?= icon('clock') ?> <span>Code expires in <b class="otp-expiry-count"></b></span></p>
            </div>
            <button class="btn btn--primary btn--block"><?= e(__('Verify code')) ?></button>
        </form>
        <form method="post" action="<?= e(url('/forgot-password/resend')) ?>" class="stack-small">
            <?= csrf_field() ?>
            <input type="hidden" name="method" value="<?= e($method) ?>">
            <input type="hidden" name="identifier" value="<?= e($identifier) ?>">
            <button class="btn btn--secondary btn--block otp-resend-btn" data-wait="<?= (int) $resendIn ?>" <?= $resendIn > 0 ? 'disabled' : '' ?>><?= e(__('Resend code')) ?></button>
            <p class="field-hint otp-resend-status" data-ready-text="Didn't get it? Resend now."><?= $resendIn > 0 ? "You can resend in <b class=\"otp-resend-count\">" . (int) $resendIn . "</b>s." : "Didn't get it? Resend now." ?></p>
        </form>
    <?php endif; ?>
    <p class="auth-switch"><a href="<?= e(url('/forgot-password')) ?>"><?= e(__('Start again')) ?></a> · <a href="<?= e(url('/sign-in')) ?>"><?= e(__('Back to sign in')) ?></a></p>
</section>
