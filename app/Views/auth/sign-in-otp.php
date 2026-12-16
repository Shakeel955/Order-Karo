<?php
/** Sign in with a one-time code: shows the masked number and the code field (LOG-03). */
$masked = $masked ?? '';
$resendIn = $resendIn ?? 0;
$expiresIn = $expiresIn ?? 0;
$developmentCode = $developmentCode ?? '';
?>
<section class="card auth-card">
    <?php if ($developmentCode !== ''): ?>
        <p class="banner banner--warning"><strong>Development SMS mode:</strong>&nbsp; No real text was sent. Use test code <strong><?= e($developmentCode) ?></strong>.</p>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/sign-in/otp/verify')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="field">
            <label for="code"><?= e(__('Enter the 6-digit code sent to')) ?> <?= e($masked ?: 'your number') ?></label>
            <input type="text" id="code" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" class="code-input">
            <?= error('code') ?>
            <p class="field-hint otp-expiry" id="otp-expiry" data-seconds="<?= (int) $expiresIn ?>">
                <?= icon('clock') ?> <span>Code expires in <b id="otp-expiry-count"></b></span>
            </p>
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Verify and sign in')) ?></button>
    </form>
    <form method="post" action="<?= e(url('/sign-in/otp/resend')) ?>" class="stack-small">
        <?= csrf_field() ?>
        <button class="btn btn--secondary btn--block" id="otp-resend-btn" data-wait="<?= (int) $resendIn ?>" <?= $resendIn > 0 ? 'disabled' : '' ?>><?= e(__('Resend code')) ?></button>
        <p class="field-hint otp-resend-status" id="otp-resend-status" data-ready-text="Didn't get it? Resend now.">
            <?= $resendIn > 0 ? "You can resend in <b id=\"otp-resend-count\">" . (int) $resendIn . "</b>s." : "Didn't get it? Resend now." ?>
        </p>
    </form>
    <p class="auth-switch"><?= e(__('Not you?')) ?> <a href="<?= e(url('/sign-in')) ?>"><?= e(__('Back to sign in')) ?></a></p>
</section>
<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('DOMContentLoaded', () => {
    const formatTime = (seconds) => {
        seconds = Math.max(0, seconds);
        const minutes = Math.floor(seconds / 60);
        const remainder = seconds % 60;
        return minutes + ':' + String(remainder).padStart(2, '0');
    };

    const expiry = document.getElementById('otp-expiry');
    const expiryCount = document.getElementById('otp-expiry-count');
    let expiresLeft = parseInt(expiry?.dataset.seconds || '0', 10);
    if (expiry && expiryCount) {
        const expiryTimer = setInterval(() => {
            expiresLeft -= 1;
            if (expiresLeft <= 0) {
                clearInterval(expiryTimer);
                expiryCount.textContent = '0:00';
                expiry.classList.add('otp-expired');
                const label = expiry.querySelector('span');
                if (label) label.textContent = 'Code expired. Request a new code.';
            } else {
                expiryCount.textContent = formatTime(expiresLeft);
            }
        }, 1000);
        if (expiresLeft > 0) expiryCount.textContent = formatTime(expiresLeft);
    }

    const resendBtn = document.getElementById('otp-resend-btn');
    const resendStatus = document.getElementById('otp-resend-status');
    let resendLeft = parseInt(resendBtn?.dataset.wait || '0', 10);
    if (resendBtn && resendStatus) {
        const resendTimer = setInterval(() => {
            resendLeft -= 1;
            if (resendLeft <= 0) {
                clearInterval(resendTimer);
                resendBtn.disabled = false;
                resendStatus.textContent = resendStatus.dataset.readyText || "Didn't get it? Resend now.";
            } else {
                const count = document.getElementById('otp-resend-count');
                if (count) count.textContent = String(resendLeft);
            }
        }, 1000);
    }
});
</script>
