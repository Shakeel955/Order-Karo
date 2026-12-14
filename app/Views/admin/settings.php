<?php
/** Settings: every defined setting, opening hours, login methods and payment methods. */
$definitions = $definitions ?? [];
$values = $values ?? [];
$loginMethods = $loginMethods ?? [];
$paymentMethods = $paymentMethods ?? [];
$integrations = $integrations ?? ['sms' => [], 'google' => [], 'payments' => []];
$days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$hours = $values['opening_hours'] ?? [];
$methodLabels = [
    'id_password' => 'Student ID / username + password',
    'mobile_password' => 'Mobile number + password (verified mobiles)',
    'mobile_otp' => 'Mobile number + one-time code',
    'google' => 'Google (linked accounts)',
];
?>
<div class="page-head">
    <div><h1>Settings</h1><p class="muted">Changes apply at once, without redeploying, and are written to the audit log.</p></div>
</div>

<form method="post" action="<?= e(url('/admin/settings')) ?>" class="stack">
    <?= csrf_field() ?>
    <section class="card stack">
        <h2>All settings</h2>
        <p class="muted">Tax, discounts, wallet, loyalty, group orders, approvals, fraud thresholds and timings. Amounts marked paisa are stored in paisa (100 paisa = Rs 1); the approval threshold is also in paisa.</p>
        <?php foreach ($definitions as $key => $definition): ?>
            <?php
            if ($key === 'opening_hours') continue;
            [$default, $label, $unit, $min, $max] = $definition;
            $value = $values[$key] ?? $default;
            ?>
            <?php if (is_bool($default)): ?>
                <label class="option-row">
                    <input type="checkbox" name="<?= e($key) ?>" value="1" <?= checked((bool) $value) ?>>
                    <span><?= e($label) ?></span>
                </label>
            <?php else: ?>
                <div class="field">
                    <label for="setting-<?= e($key) ?>"><?= e($label) ?><?= $unit !== '' ? ' (' . e($unit) . ')' : '' ?></label>
                    <input id="setting-<?= e($key) ?>" name="<?= e($key) ?>"
                           type="<?= is_int($default) ? 'number' : 'text' ?>"
                           value="<?= e(old($key, $value)) ?>"
                           <?= is_int($default) ? 'min="' . e($min) . '" max="' . e($max) . '"' : 'maxlength="' . e($max) . '"' ?>>
                    <?php if (error($key) !== ''): ?><p class="field-error"><?= e(error($key)) ?></p><?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <p class="muted">The unpaid alert must come before the unpaid expiry, and Red after must be later than Amber after.</p>
    </section>

    <section class="card stack">
        <h2>Opening hours</h2>
        <?php if (error('opening_hours') !== ''): ?><p class="field-error"><?= e(error('opening_hours')) ?></p><?php endif; ?>
        <?php foreach ($days as $day => $name): ?>
            <?php $today = $hours[$day] ?? null; ?>
            <div class="hours-row">
                <span><?= e($name) ?></span>
                <label>Open <input type="time" name="open_<?= e($day) ?>" value="<?= e($today[0] ?? '08:00') ?>"></label>
                <label>Close <input type="time" name="close_<?= e($day) ?>" value="<?= e($today[1] ?? '20:00') ?>"></label>
                <label><input type="checkbox" name="closed_<?= e($day) ?>" value="1" <?= checked($today === null) ?>> Closed</label>
            </div>
        <?php endforeach; ?>
    </section>

    <section class="card stack">
        <h2>Login methods</h2>
        <p class="muted">System-wide switches. A method can also be switched off for one person in Users and access.
        Google only appears when OAuth credentials are configured; one-time codes need an SMS provider in production.</p>
        <input type="hidden" name="login_methods_present" value="1">
        <?php foreach ($loginMethods as $method): ?>
            <label class="option-row">
                <input type="checkbox" name="login_method[]" value="<?= e($method['code']) ?>" <?= checked((bool) $method['is_enabled']) ?>>
                <span><?= e($methodLabels[$method['code']] ?? $method['name'] ?? $method['code']) ?></span>
            </label>
        <?php endforeach; ?>
    </section>

    <button class="btn btn--primary">Save settings</button>
</form>

<section class="card stack">
    <h2>External integrations</h2>
    <p class="muted">Live status of configured services. Missing or incomplete integrations remain disabled.</p>
    <?php foreach ([$integrations['email'] ?? [], $integrations['sms'] ?? [], $integrations['google'] ?? []] as $integration): ?>
        <?php if ($integration !== []): ?>
            <div class="row-between">
                <strong><?= e($integration['name']) ?></strong>
                <span class="badge badge--<?= $integration['state'] === 'live' ? 'olive' : ($integration['state'] === 'development' ? 'amber' : 'slate') ?>"><?= e(ucfirst($integration['state'])) ?></span>
            </div>
            <p class="muted"><?= e($integration['detail']) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php foreach (($integrations['payments'] ?? []) as $integration): ?>
        <div class="row-between">
            <strong><?= e($integration['name']) ?></strong>
            <span class="badge badge--<?= $integration['state'] === 'live' ? 'olive' : 'slate' ?>"><?= e(ucfirst($integration['state'])) ?></span>
        </div>
        <p class="muted"><?= e($integration['detail']) ?></p>
    <?php endforeach; ?>
</section>

<form method="post" action="<?= e(url('/admin/settings/payment-methods')) ?>" class="stack">
    <?= csrf_field() ?>
    <section class="card stack">
        <h2>Payment methods</h2>
        <p class="muted">Switched-off methods disappear from checkout and the counter at once. Existing orders keep their payment history.</p>
        <?php foreach ($paymentMethods as $method): ?>
            <label class="option-row">
                <input type="checkbox" name="payment_method[]" value="<?= e($method['code']) ?>" <?= checked((bool) $method['is_enabled']) ?>>
                <span><?= e($method['name']) ?> <span class="muted">(<?= e($method['code']) ?>)</span></span>
            </label>
        <?php endforeach; ?>
        <?php if ($paymentMethods === []): ?><p class="muted">No payment methods are configured.</p><?php endif; ?>
    </section>
    <button class="btn btn--primary">Save payment methods</button>
</form>
