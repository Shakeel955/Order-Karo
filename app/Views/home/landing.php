<?php /** Landing page for signed-out visitors. */ ?>
<section class="landing">
    <h1><?= e(__('Order at your table or at the counter.')) ?></h1>
    <p><?= e($cafeName) ?> <?= e(__('serves the school cafe. Sign in to browse the menu, order from your table and pay online, by wallet or in cash.')) ?></p>
    <p class="landing-actions">
        <a class="btn btn--primary" href="<?= e(url('/sign-in')) ?>"><?= e(__('Sign in')) ?></a>
        <a class="btn btn--secondary" href="<?= e(url('/sign-up')) ?>"><?= e(__('Create an account')) ?></a>
    </p>
    <p class="muted">
        <?= e(__('Language')) ?>:
        <a href="<?= e(url('/sign-in?lang=en')) ?>">English</a> ·
        <a href="<?= e(url('/sign-in?lang=ur')) ?>">اردو</a>
    </p>
</section>
