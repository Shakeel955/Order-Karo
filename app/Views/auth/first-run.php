<?php /** First-run setup: create the first admin (needs the FIRST_RUN_TOKEN from the server settings). */ ?>
<section class="card auth-card">
    <h1><?= e(__('First-run setup')) ?></h1>
    <p class="field-hint"><?= e(__('Create the first admin. Demo accounts are switched off when you finish.')) ?></p>
    <form method="post" action="<?= e(url('/first-run')) ?>" novalidate autocomplete="off">
        <?= csrf_field() ?>
        <div class="field"><label for="setup_token"><?= e(__('Setup token')) ?></label>
            <input type="password" id="setup_token" name="setup_token" required autocomplete="off"></div>
        <div class="field"><label for="full_name"><?= e(__('Full name')) ?></label>
            <input type="text" id="full_name" name="full_name" value="<?= old('full_name') ?>" required></div>
        <div class="field"><label for="username"><?= e(__('Username')) ?></label>
            <input type="text" id="username" name="username" value="<?= old('username') ?>" required autocomplete="username"></div>
        <div class="field"><label for="password"><?= e(__('Password (12+ characters, letters and digits)')) ?></label>
            <input type="password" id="password" name="password" required autocomplete="new-password"></div>
        <button class="btn btn--primary btn--block"><?= e(__('Create admin')) ?></button>
    </form>
</section>
