<?php
/** Profile: details, password, mobile change, Google link, sessions (P1-AUTH-15, LOG-04, LOG-07). */
$user = $user ?? [];
$sessions = $sessions ?? [];
$googleEmail = $googleEmail ?? null;
$googleEnabled = $googleEnabled ?? false;
$maskedMobile = $maskedMobile ?? '';
$isCustomer = ($user['role'] ?? '') === 'customer';
$tr = $isCustomer ? fn (string $text): string => __($text) : fn (string $text): string => $text;
$walletBalance = (int) ($walletBalance ?? 0);
$loyaltyPoints = (int) ($loyaltyPoints ?? 0);
$unreadNotifications = (int) ($unreadNotifications ?? 0);
?>
<div class="stack">
    <?php if ($isCustomer): ?>
        <form method="post" action="<?= e(url('/sign-out')) ?>" class="signout-row"><?= csrf_field() ?><button class="btn btn--secondary"><?= e(__('Sign out')) ?></button></form>
        <nav class="account-grid" aria-label="<?= e($tr('Your account')) ?>">
            <a class="account-card" href="<?= e(url('/wallet')) ?>">
                <strong><?= e($tr('Wallet')) ?></strong><span><?= e(money($walletBalance)) ?></span>
            </a>
            <a class="account-card" href="<?= e(url('/notifications')) ?>">
                <strong><?= e($tr('Notifications')) ?></strong>
                <span><?= $unreadNotifications > 0 ? e($unreadNotifications . ' ' . $tr('unread')) : e($tr('All caught up')) ?></span>
            </a>
            <a class="account-card" href="<?= e(url('/favourites')) ?>">
                <strong><?= e($tr('Favourites')) ?></strong><span><?= e($tr('Your saved items')) ?></span>
            </a>
            <a class="account-card" href="<?= e(url('/groups')) ?>">
                <strong><?= e($tr('Group orders')) ?></strong><span><?= e($tr('Order together, pay your share')) ?></span>
            </a>
            <a class="account-card" href="<?= e(url('/loyalty')) ?>">
                <strong><?= e($tr('Loyalty')) ?></strong><span><?= e($loyaltyPoints) ?> <?= e($tr('points')) ?></span>
            </a>
            <form method="post" action="<?= e(url('/language')) ?>" class="account-card language-switch">
                <?= csrf_field() ?>
                <strong><?= e($tr('Language')) ?></strong>
                <span>
                    <button class="btn btn--small <?= \App\Core\I18n::locale() === 'en' ? 'btn--primary' : 'btn--ghost' ?>" name="language" value="en">English</button>
                    <button class="btn btn--small <?= \App\Core\I18n::locale() === 'ur' ? 'btn--primary' : 'btn--ghost' ?>" name="language" value="ur">اردو</button>
                </span>
            </form>
        </nav>
        <?= partial('partials/get-app', ['variant' => 'card']) ?>
        <?= partial('partials/push-card') ?>
        <form method="post" action="<?= e(url('/profile/offers')) ?>" class="account-card stack-small">
            <?= csrf_field() ?>
            <label class="checkbox"><input type="checkbox" name="offers" value="1" <?= !empty($user['marketing_opt_in']) ? 'checked' : '' ?>> <?= e(__('Send me offers by email')) ?></label>
            <button class="btn btn--secondary btn--small"><?= e(__('Save')) ?></button>
        </form>
    <?php endif; ?>
    <?php if (!$isCustomer): $open = \App\Services\StaffHrService::openShift((int) $user['id']); ?>
        <section class="card stack">
            <h2>Attendance</h2>
            <p class="muted"><?= $open ? 'You clocked in at ' . e(\App\Core\Clock::format($open['clock_in'], 'H:i')) . '.' : 'You are not clocked in.' ?></p>
            <form method="post" action="<?= e(url('/staff/clock')) ?>"><?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= $open ? 'out' : 'in' ?>">
                <button class="btn btn--primary"><?= $open ? 'Clock out' : 'Clock in' ?></button></form>
        </section>
    <?php endif; ?>
    <section class="card">
        <h2><?= e($tr('Your details')) ?></h2>
        <form method="post" action="<?= e(url('/profile/details')) ?>" class="form-grid">
            <?= csrf_field() ?>
            <div class="field">
                <label for="full_name"><?= e($tr('Full name')) ?></label>
                <input type="text" id="full_name" name="full_name" value="<?= e($user['full_name']) ?>">
            </div>
            <?php if ($isCustomer): ?>
                <div class="field">
                    <label for="class_name"><?= e($tr('Class')) ?></label>
                    <input type="text" id="class_name" name="class_name" value="<?= e($user['class_name']) ?>">
                </div>
            <?php endif; ?>
            <?php if ($isCustomer): ?>
                <div class="field">
                    <label for="language"><?= e($tr('Language')) ?></label>
                    <select id="language" name="language">
                        <option value="en" <?= selected(($user['language'] ?? 'en') === 'en') ?>>English</option>
                        <option value="ur" <?= selected(($user['language'] ?? '') === 'ur') ?>>اردو (Urdu)</option>
                    </select>
                    <p class="field-hint"><?= e($tr('The customer screens switch language at once; staff screens stay in English.')) ?></p>
                </div>
            <?php endif; ?>
            <div><button class="btn btn--primary"><?= e($tr('Save details')) ?></button></div>
        </form>
        <p class="field-hint">Student ID: <?= e($user['student_id'] ?? '—') ?> · Mobile: <?= e($maskedMobile ?: 'not set') ?></p>
    </section>

    <section class="card">
        <h2><?= e($tr('Two-step verification (authenticator app)')) ?></h2>
        <p><a class="btn btn--ghost" href="<?= e(url('/profile/two-factor')) ?>"><?= e(App\Services\TwoFactorService::isEnabled($user) ? $tr('Two-step verification is on.') : $tr('Turn on')) ?></a></p>
    </section>
    <section class="card">
        <h2><?= e($tr('Password')) ?></h2>
        <form method="post" action="<?= e(url('/profile/password')) ?>" class="form-grid">
            <?= csrf_field() ?>
            <div class="field">
                <label for="current_password"><?= e($tr('Current password')) ?></label>
                <input type="password" id="current_password" name="current_password" autocomplete="current-password" <?= invalid('current_password') ?>>
                <?= error('current_password') ?>
            </div>
            <div class="field">
                <label for="password"><?= e($tr('New password')) ?></label>
                <input type="password" id="password" name="password" autocomplete="new-password" <?= invalid('password') ?>>
                <?= error('password') ?>
            </div>
            <div class="field">
                <label for="password_confirmation"><?= e($tr('Repeat the new password')) ?></label>
                <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" <?= invalid('password_confirmation') ?>>
                <?= error('password_confirmation') ?>
            </div>
            <div><button class="btn btn--primary"><?= e($tr('Change password')) ?></button></div>
        </form>
        <p class="field-hint"><?= e($tr('The change takes effect at once.')) ?></p>
    </section>

    <?php if ($isCustomer): ?>
    <section class="card">
        <h2><?= e($tr('Mobile number')) ?></h2>
        <p>Current: <strong><?= e($maskedMobile ?: 'not set') ?></strong></p>
        <form method="post" action="<?= e(url('/profile/mobile')) ?>" class="form-grid">
            <?= csrf_field() ?>
            <div class="field">
                <label for="mobile_number"><?= e($tr('New mobile number')) ?></label>
                <input type="tel" id="mobile_number" name="mobile_number" inputmode="tel" placeholder="e.g. 0300 1234567" <?= invalid('mobile_number') ?>>
                <?= error('mobile_number') ?>
            </div>
            <div><button class="btn btn--secondary"><?= e($tr('Change number')) ?></button></div>
        </form>
        <p class="field-hint">We send a code to the new number. The old number stops receiving codes once the change is verified.</p>
    </section>
    <?php endif; ?>

    <section class="card">
        <h2><?= e($tr('Google account')) ?></h2>
        <?php if ($googleEmail !== null): ?>
            <p>Linked to <strong><?= e($googleEmail) ?></strong>.</p>
            <form method="post" action="<?= e(url('/profile/google/unlink')) ?>"><?= csrf_field() ?><button class="btn btn--danger">Unlink Google account</button></form>
        <?php elseif ($googleEnabled): ?>
            <p>No Google account is linked yet. You can link one and then sign in with it.</p>
            <a class="btn btn--secondary" href="<?= e(url('/profile/google/link')) ?>">Link a Google account</a>
        <?php else: ?>
            <p class="muted">Google sign-in is not configured for this cafe.</p>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2><?= e($tr('Active sessions')) ?></h2>
        <p class="field-hint">Each sign-in is a session. Ending one signs it out on its next request.</p>
        <table class="table">
            <thead><tr><th scope="col">Device</th><th scope="col">Screen</th><th scope="col">Last activity</th><th scope="col"></th></tr></thead>
            <tbody>
            <?php foreach ($sessions as $session): ?>
                <tr>
                    <td><?= e($session['device']) ?><?= ($session['is_current'] ?? false) ? ' <span class="badge badge--olive">This device</span>' : '' ?></td>
                    <td><?= e(ucfirst((string) ($session['screen'] ?? '—'))) ?></td>
                    <td><?= e(\App\Core\Clock::format($session['last_activity_at'])) ?></td>
                    <td>
                        <form method="post" action="<?= e(url('/profile/sessions/' . $session['id'] . '/end')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <button class="btn btn--ghost btn--small">End</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <form method="post" action="<?= e(url('/profile/sessions/end-others')) ?>"><?= csrf_field() ?><button class="btn btn--secondary">End all other sessions</button></form>
    </section>
</div>
