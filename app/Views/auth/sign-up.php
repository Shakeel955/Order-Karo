<?php
/** Sign up: full name, class, identifier, password with a live policy checklist (P1-AUTH-09, 12). */
$googleEnabled = $googleEnabled ?? false;
$errors = \App\Core\View::errors();
?>
<section class="card auth-card">
    <header class="auth-card__header">
        <p><?= e(__('Start ordering')) ?></p>
        <h2><?= e(__('Create your account')) ?></h2>
        <span><?= e(__('A few details are all you need to begin.')) ?></span>
    </header>
    <form method="post" action="<?= e(url('/sign-up')) ?>" id="signup-form" novalidate>
        <?= csrf_field() ?>
        <div class="field">
            <label for="full_name"><?= e(__('Full name')) ?></label>
            <input type="text" id="full_name" name="full_name" autocomplete="name" value="<?= old('full_name') ?>" <?= invalid('full_name') ?>>
            <?= error('full_name') ?>
        </div>
        <div class="field">
            <label for="class_name">Class <span class="muted">(optional)</span></label>
            <input type="text" id="class_name" name="class_name" value="<?= old('class_name') ?>" placeholder="e.g. Class 11-B" <?= invalid('class_name') ?>>
            <?= error('class_name') ?>
        </div>
        <div class="field">
            <label for="student_id">Student ID <span class="muted">(or mobile number below)</span></label>
            <input type="text" id="student_id" name="student_id" value="<?= old('student_id') ?>" placeholder="e.g. 2024-0153" <?= invalid('student_id') ?>>
            <?= error('student_id') ?>
        </div>
        <div class="field">
            <label for="email">Email address <span class="muted">(required)</span></label>
            <input type="email" id="email" name="email" autocomplete="email" value="<?= old('email') ?>" placeholder="you@example.com" <?= invalid('email') ?>>
            <?= error('email') ?>
        </div>
        <div class="field">
            <label for="mobile_number">Mobile number <span class="muted">(optional)</span></label>
            <input type="tel" id="mobile_number" name="mobile_number" inputmode="tel" value="<?= old('mobile_number') ?>" placeholder="e.g. 0300 1234567" <?= invalid('mobile_number') ?>>
            <?= error('mobile_number') ?>
        </div>
        <div class="field">
            <label for="password"><?= e(__('Password')) ?></label>
            <input type="password" id="password" name="password" autocomplete="new-password" aria-describedby="pw-rule-1 pw-rule-2 pw-rule-3" <?= invalid('password') ?>>
            <?= error('password') ?>
            <ul class="pw-checklist" aria-live="polite">
                <li id="pw-rule-1" data-rule="length"><span class="pw-mark" aria-hidden="true"></span>At least 8 characters</li>
                <li id="pw-rule-2" data-rule="chars"><span class="pw-mark" aria-hidden="true"></span>Letters and digits</li>
                <li id="pw-rule-3" data-rule="notid"><span class="pw-mark" aria-hidden="true"></span>Different from your ID</li>
            </ul>
        </div>
        <p class="field-hint"><?= e(__('By creating an account you agree to the')) ?> <a href="<?= e(url('/terms')) ?>"><?= e(__('Terms')) ?></a> <?= e(__('and')) ?> <a href="<?= e(url('/privacy')) ?>"><?= e(__('Privacy policy')) ?></a>.</p>
        <button class="btn btn--primary btn--block"><?= e(__('Send verification code')) ?></button>
    </form>
    <?php if ($googleEnabled): ?>
        <div class="divider" role="separator"><span>or</span></div>
        <a class="btn btn--google btn--block" href="<?= e(url('/sign-up/google')) ?>">
            <svg class="icon" viewBox="0 0 48 48" aria-hidden="true"><use href="<?= e(asset('img/icons.svg')) ?>#google"></use></svg>
            Sign up with Google
        </a>
    <?php endif; ?>
    <p class="auth-switch"><?= e(__('Already have an account?')) ?> <a href="<?= e(url('/sign-in')) ?>"><?= e(__('Sign in')) ?></a></p>
</section>
<script nonce="<?= e(csp_nonce()) ?>">
// Live password policy checklist (P1-AUTH-12): marks each rule as it is met.
document.addEventListener('DOMContentLoaded', () => {
    const input = document.getElementById('password');
    if (!input) return;
    const idField = document.getElementById('student_id');
    const check = () => {
        const value = input.value;
        const id = (idField && idField.value ? idField.value : '').trim();
        const rules = {
            length: value.length >= 8,
            chars: /[A-Za-z]/.test(value) && /\d/.test(value),
            notid: id === '' || value.toLowerCase() !== id.toLowerCase(),
        };
        document.querySelectorAll('.pw-checklist li').forEach((li) => {
            const ok = rules[li.dataset.rule];
            li.classList.toggle('is-ok', !!ok);
            li.querySelector('.pw-mark').textContent = ok ? '✓' : '○';
        });
    };
    input.addEventListener('input', check);
    if (idField) idField.addEventListener('input', check);
    check();
});
</script>
