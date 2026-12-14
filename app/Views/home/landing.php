<?php /** Landing page for signed-out visitors. */ ?>
<section class="landing">
    <div class="landing__copy">
        <p class="landing__eyebrow"><?= e(__('Modern campus cafe')) ?></p>
        <h1><?= e(__('Fresh orders,')) ?><br><span><?= e(__('without the wait.')) ?></span></h1>
        <p class="landing__lead"><?= e($cafeName) ?> <?= e(__('makes ordering simple. Browse the menu, choose your table or counter pickup, and keep every order in one place.')) ?></p>
        <div class="landing__actions">
            <a class="btn btn--primary" href="<?= e(url('/sign-in')) ?>"><?= e(__('Sign in')) ?> <?= icon('arrow-right') ?></a>
            <a class="btn btn--secondary" href="<?= e(url('/sign-up')) ?>"><?= e(__('Create an account')) ?></a>
        </div>
        <div class="landing__trust">
            <span><?= icon('check-circle') ?> <?= e(__('Fast ordering')) ?></span>
            <span><?= icon('check-circle') ?> <?= e(__('Live order status')) ?></span>
            <span><?= icon('check-circle') ?> <?= e(__('Secure account')) ?></span>
        </div>
        <p class="landing__language">
            <?= e(__('Language')) ?>:
            <a href="<?= e(url('/sign-in?lang=en')) ?>">English</a>
            <a href="<?= e(url('/sign-in?lang=ur')) ?>">اردو</a>
        </p>
    </div>
    <div class="landing__visual" aria-hidden="true">
        <div class="landing__halo"></div>
        <img src="<?= e(asset('img/food-burger.svg')) ?>" alt="">
        <div class="landing__float landing__float--top">
            <span><?= icon('clock') ?></span>
            <div><strong><?= e(__('Ready fast')) ?></strong><small><?= e(__('Live updates')) ?></small></div>
        </div>
        <div class="landing__float landing__float--bottom">
            <span><?= icon('check-circle') ?></span>
            <div><strong><?= e(__('Order placed')) ?></strong><small><?= e(__('We will take it from here')) ?></small></div>
        </div>
    </div>
</section>
<section class="landing__features" aria-label="<?= e(__('Why Order Karo')) ?>">
    <article><span><?= icon('menu') ?></span><h2><?= e(__('A menu that is easy to browse')) ?></h2><p><?= e(__('Search categories and find the item you want in seconds.')) ?></p></article>
    <article><span><?= icon('table') ?></span><h2><?= e(__('Table or counter')) ?></h2><p><?= e(__('Choose where you are ordering from and keep your order connected.')) ?></p></article>
    <article><span><?= icon('receipt') ?></span><h2><?= e(__('Every order in one place')) ?></h2><p><?= e(__('Track status, reorder favourites and keep your account tidy.')) ?></p></article>
</section>
