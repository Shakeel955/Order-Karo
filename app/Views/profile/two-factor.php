<?php
/** Profile: turn two-step verification on or off. */
$enabled = $enabled ?? false;
?>
<section class="card">
    <h1><?= e(__('Two-step verification')) ?></h1>
    <?php if (!empty($recoveryCodes)): ?>
        <p class="banner banner--warning"><strong><?= e(__('Save these recovery codes now.')) ?></strong>
            <?= e(__('Each works once if you lose your phone. They are not shown again.')) ?></p>
        <ul class="recovery-codes"><?php foreach ($recoveryCodes as $c): ?><li><code><?= e($c) ?></code></li><?php endforeach; ?></ul>
    <?php endif; ?>
    <?php if ($enabled): ?>
        <p><?= e(__('Two-step verification is on.')) ?> <?= e((string) ($remaining ?? 0)) ?> <?= e(__('recovery codes left.')) ?></p>
        <form method="post" action="<?= e(url('/profile/two-factor/disable')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field"><label for="password"><?= e(__('Current password')) ?></label>
                <input type="password" id="password" name="password" autocomplete="current-password" required></div>
            <div class="field"><label for="code"><?= e(__('Code')) ?></label>
                <input type="text" id="code" name="code" autocomplete="one-time-code" required></div>
            <button class="btn btn--ghost"><?= e(__('Turn off')) ?></button>
        </form>
    <?php else: ?>
        <p><?= e(__('Scan this with an authenticator app (Google Authenticator, Microsoft Authenticator, Aegis), then enter the 6-digit code.')) ?></p>
        <div class="qr"><?= $qr ?></div>
        <p class="field-hint"><?= e(__('Or enter this key by hand:')) ?> <code><?= e($secret) ?></code></p>
        <form method="post" action="<?= e(url('/profile/two-factor/enable')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field"><label for="code"><?= e(__('6-digit code')) ?></label>
                <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" required></div>
            <button class="btn btn--primary"><?= e(__('Turn on')) ?></button>
        </form>
    <?php endif; ?>
</section>
