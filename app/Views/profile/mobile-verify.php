<?php
/** Verify the code for a mobile-number change (P1-AUTH-15). */
$masked = $masked ?? '';
$resendIn = $resendIn ?? 60;
$expiresIn = $expiresIn ?? 300;
?>
<section class="stack">
    <section class="card">
        <h2><?= e(__('Verify your new number')) ?></h2>
        <p><?= e(__('Enter the 6-digit code sent to')) ?> <strong><?= e($masked) ?></strong>.</p>
        <form method="post" action="<?= e(url('/profile/mobile/verify')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label for="code"><?= e(__('6-digit code')) ?></label>
                <input type="text" id="code" name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" class="code-input">
            </div>
            <p class="field-hint otp-expiry" data-seconds="<?= (int) $expiresIn ?>"><?= icon('clock') ?> <span>Code expires in <b class="otp-expiry-count"></b></span></p>
            <button class="btn btn--primary"><?= e(__('Verify and update')) ?></button>
        </form>
        <form method="post" action="<?= e(url('/profile/mobile/resend')) ?>">
            <?= csrf_field() ?>
            <button class="btn btn--secondary otp-resend-btn" data-wait="<?= (int) $resendIn ?>" <?= $resendIn > 0 ? 'disabled' : '' ?>><?= e(__('Resend code')) ?></button>
            <p class="field-hint otp-resend-status" data-ready-text="Didn't get it? Resend now."><?= $resendIn > 0 ? "You can resend in <b class=\"otp-resend-count\">" . (int) $resendIn . "</b>s." : "Didn't get it? Resend now." ?></p>
        </form>
        <p class="auth-switch"><a href="<?= e(url('/profile')) ?>"><?= e(__('Cancel')) ?></a></p>
    </section>
</div>
