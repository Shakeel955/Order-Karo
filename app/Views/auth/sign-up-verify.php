<?php
/** Verify the 6-digit code sent by email (P1-AUTH-10). */
$masked = $masked ?? '';
$requestId = $requestId ?? 0;
$resendIn = $resendIn ?? 60;
$expiresIn = $expiresIn ?? 300;
$errors = \App\Core\View::errors();
$developmentCode = $developmentCode ?? '';
?>
<section class="card auth-card">
    <?php if ($developmentCode !== ''): ?>
        <p class="banner banner--warning"><strong>Development email mode:</strong>&nbsp; No real email was sent. Use test code <strong><?= e($developmentCode) ?></strong>.</p>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/sign-up/verify')) ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="request_id" value="<?= e((string) $requestId) ?>">
        <p class="banner banner--info"><?= icon('chat') ?> The verification code is sent to your email address.</p>
        <div class="field">
            <label for="code"><?= e(__('Enter the 6-digit code sent to')) ?> <?= e($masked) ?></label>
            <input type="text" id="code" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code"
                   class="code-input" <?= invalid('code') ?> <?= isset($errors['code']) ? 'aria-invalid="true" aria-describedby="code-error"' : '' ?>>
            <?= error('code') ?>
            <p class="field-hint otp-expiry" data-seconds="<?= (int) $expiresIn ?>"><?= icon('clock') ?> <span>Code expires in <b class="otp-expiry-count"></b></span></p>
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Verify and continue')) ?></button>
    </form>
    <form method="post" action="<?= e(url('/sign-up/resend')) ?>" class="stack-small">
        <?= csrf_field() ?>
        <button class="btn btn--secondary btn--block" id="resend-btn" data-wait="<?= (int) $resendIn ?>" <?= $resendIn > 0 ? 'disabled' : '' ?>><?= e(__('Resend code')) ?></button>
        <?php if ($resendIn > 0): ?>
            <p class="field-hint">You can resend in <span id="resend-count"><?= (int) $resendIn ?></span> s. Up to 5 times an hour.</p>
        <?php else: ?>
            <p class="field-hint">Didn't get it? Resend, up to 5 times an hour.</p>
        <?php endif; ?>
    </form>
    <p class="auth-switch">Wrong email? <a href="<?= e(url('/sign-up')) ?>">Change it</a></p>
</section>
<script nonce="<?= e(csp_nonce()) ?>">
// Countdown for the resend button.
document.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('resend-btn');
    const counter = document.getElementById('resend-count');
    if (!btn || !counter) return;
    let left = parseInt(btn.dataset.wait || '0', 10);
    if (left <= 0) return;
    const timer = setInterval(() => {
        left -= 1;
        counter.textContent = String(left);
        if (left <= 0) { clearInterval(timer); btn.disabled = false; }
    }, 1000);
});
</script>
