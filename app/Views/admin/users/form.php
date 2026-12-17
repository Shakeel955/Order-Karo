<?php
/** Create or edit a user. */
$user = $user ?? null;
$isEdit = $user !== null;
$values = $isEdit ? [
    'full_name' => $user['full_name'], 'role' => $user['role'], 'username' => $user['username'],
    'student_id' => $user['student_id'], 'class_name' => $user['class_name'], 'mobile_number' => \App\Core\Phone::local($user['mobile_number']),
] : array_fill_keys(['full_name', 'role', 'username', 'student_id', 'class_name', 'mobile_number'], '');
$values = array_map(fn ($v) => (string) ($v ?? ''), $values);
?>
<div class="page-head"><h1><?= $isEdit ? 'Edit user' : 'New user' ?></h1><a class="btn btn--ghost" href="<?= e(url('/admin/users')) ?>">Back to list</a></div>
<section class="card" style="max-width:640px">
    <form method="post" action="<?= e($isEdit ? url('/admin/users/' . $user['id']) : url('/admin/users')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="field">
            <label for="full_name">Full name *</label>
            <input type="text" id="full_name" name="full_name" value="<?= old('full_name', $values['full_name']) ?>" <?= invalid('full_name') ?>>
            <?= error('full_name') ?>
        </div>
        <div class="field">
            <label for="role">Role *</label>
            <select id="role" name="role">
                <?php foreach (['customer', 'order_taker', 'kitchen_staff', 'admin'] as $r): ?>
                    <option value="<?= e($r) ?>" <?= selected(old('role', $values['role']) === $r) ?>><?= e(\App\Core\Auth::roleName($r)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php $customRoles = \App\Services\PermissionService::all(); if ($customRoles !== []): ?>
        <div class="field">
            <label for="custom_role_id">Custom role <span class="muted">(optional, must match the role above)</span></label>
            <select id="custom_role_id" name="custom_role_id">
                <option value="0">None, full built-in role</option>
                <?php foreach ($customRoles as $cr): ?><option value="<?= e($cr['id']) ?>" <?= selected((int) ($user['custom_role_id'] ?? 0) === (int) $cr['id']) ?>><?= e($cr['name']) ?> (<?= e(\App\Core\Auth::roleName($cr['base_role'])) ?>)</option><?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="grid-2">
            <div class="field">
                <label for="username">Username <span class="muted">(staff)</span></label>
                <input type="text" id="username" name="username" value="<?= old('username', $values['username']) ?>" <?= invalid('username') ?>>
                <?= error('username') ?>
            </div>
            <div class="field">
                <label for="student_id">Student ID <span class="muted">(customers)</span></label>
                <input type="text" id="student_id" name="student_id" value="<?= old('student_id', $values['student_id']) ?>" <?= invalid('student_id') ?>>
                <?= error('student_id') ?>
            </div>
            <div class="field">
                <label for="class_name">Class</label>
                <input type="text" id="class_name" name="class_name" value="<?= old('class_name', $values['class_name']) ?>" <?= invalid('class_name') ?>>
                <?= error('class_name') ?>
            </div>
            <div class="field">
                <label for="mobile_number">Mobile number</label>
                <input type="tel" id="mobile_number" name="mobile_number" inputmode="tel" value="<?= old('mobile_number', $values['mobile_number']) ?>" placeholder="e.g. 0300 1234567" <?= invalid('mobile_number') ?>>
                <?= error('mobile_number') ?>
            </div>
        </div>
        <?php if (!$isEdit): ?>
            <div class="field">
                <label for="password">Temporary password *</label>
                <input type="text" id="password" name="password" value="" autocomplete="off" placeholder="At least 8 characters, letters and digits" <?= invalid('password') ?>>
                <?= error('password') ?>
                <p class="field-hint">The user must set a new password at first sign-in.</p>
            </div>
        <?php endif; ?>
        <?php if ($isEdit && !empty($loginMethods)): ?>
            <fieldset class="option-group">
                <legend>Login methods for this person</legend>
                <input type="hidden" name="login_methods_present" value="1">
                <?php foreach ($loginMethods as $method): ?>
                    <label class="option-row">
                        <input type="checkbox" name="login_method[]" value="<?= e($method['code']) ?>" <?= checked((bool) $method['user_enabled']) ?>>
                        <span><?= e($method['name']) ?></span>
                    </label>
                <?php endforeach; ?>
            </fieldset>
        <?php endif; ?>
        <button class="btn btn--primary"><?= $isEdit ? 'Save changes' : 'Create user' ?></button>
    </form>
</section>

<?php if ($isEdit): ?>
<section class="card stack" style="max-width:640px">
    <h2>Ordering, wallet and PIN</h2>
    <?php if (!empty($user['order_blocked'])): ?>
        <p><span class="badge badge--terracotta"><?= icon('alert-circle') ?> Ordering blocked</span>
        <?= !empty($user['order_block_reason']) ? e($user['order_block_reason']) : '' ?></p>
    <?php endif; ?>
    <form method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/order-block')) ?>" class="stack-small">
        <?= csrf_field() ?>
        <input type="hidden" name="order_blocked" value="<?= !empty($user['order_blocked']) ? '0' : '1' ?>">
        <?php if (empty($user['order_blocked'])): ?>
            <div class="field"><label for="block-reason">Block ordering — reason (shown to the customer)</label>
            <input type="text" id="block-reason" name="reason" required maxlength="200"></div>
        <?php endif; ?>
        <button class="btn btn--secondary"><?= !empty($user['order_blocked']) ? 'Unblock ordering' : 'Block ordering' ?></button>
    </form>
    <div class="row-between">
        <span>
            <?php if ($user['role'] === 'customer'): ?>
                <a class="btn btn--secondary btn--small" href="<?= e(url('/admin/finance/wallets/' . $user['id'])) ?>">Wallet &amp; loyalty</a>
            <?php endif; ?>
        </span>
        <?php if (in_array($user['role'], ['order_taker', 'admin'], true)): ?>
            <form method="post" action="<?= e(url('/admin/users/' . $user['id'] . '/reset-pin')) ?>" class="inline-form"
                  data-confirm="Reset this PIN? A new one is set at next use.">
                <?= csrf_field() ?><button class="btn btn--secondary btn--small">Reset PIN</button>
            </form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>
