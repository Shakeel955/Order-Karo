<?php
/** Customer home: table/counter choice, account links, order again, combos, popular. */
$lastOrder = $lastOrder ?? null;
$popular = $popular ?? [];
$tableFromLink = $tableFromLink ?? null;
$combos = $combos ?? [];
$categories = $categories ?? [];
$walletBalance = (int) ($walletBalance ?? 0);
$loyaltyPoints = (int) ($loyaltyPoints ?? 0);
$unreadNotifications = (int) ($unreadNotifications ?? 0);
$favouriteCount = (int) ($favouriteCount ?? 0);
?>
<?php if ($tableFromLink !== null): ?>
    <p class="chip chip--olive"><?= icon('check-circle') ?> <?= e(__('Table')) ?> <?= e($tableFromLink) ?> <?= e(__('from your QR code')) ?></p>
<?php elseif (($orderingTable = \App\Core\Session::get('ordering_table')) !== null): ?>
    <p class="chip chip--olive"><?= icon('check-circle') ?> <?= e(__('Ordering for table')) ?> <?= e($orderingTable) ?></p>
<?php endif; ?>

<form class="home-search" method="get" action="<?= e(url('/menu')) ?>" role="search">
    <label class="visually-hidden" for="home-menu-q"><?= e(__('Search the menu')) ?></label>
    <?= icon('search') ?>
    <input id="home-menu-q" type="search" name="q" placeholder="<?= e(__('Search your favourite dish…')) ?>">
    <button class="btn btn--primary btn--small"><?= e(__('Search')) ?></button>
</form>

<?php if ($popular !== []): ?>
    <?php $heroItem = $popular[0]; ?>
    <section class="home-hero">
        <div class="home-hero__copy">
            <span class="home-hero__eyebrow"><?= e(__('Freshly made today')) ?></span>
            <h2><?= e(\App\Services\MenuService::displayName($heroItem)) ?></h2>
            <p><?= e(\App\Services\MenuService::displayDescription($heroItem) ?: __('A fresh favourite, ready when you are.')) ?></p>
            <a class="btn btn--primary" href="<?= e(url('/menu/items/' . $heroItem['id'])) ?>">
                <?= e(__('Order now')) ?> <?= icon('menu') ?>
            </a>
        </div>
        <?php if (image_url($heroItem['thumb_path'] ?? $heroItem['image_path'] ?? null) !== null): ?>
            <img class="home-hero__image" src="<?= e(image_url($heroItem['thumb_path'] ?? $heroItem['image_path'])) ?>" alt="">
        <?php else: ?>
            <span class="home-hero__placeholder"><?= icon('cup') ?></span>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($categories !== []): ?>
    <section class="home-section">
        <div class="section-heading">
            <h2><?= e(__('Browse categories')) ?></h2>
            <a href="<?= e(url('/menu')) ?>"><?= e(__('View all')) ?> <?= icon('menu') ?></a>
        </div>
        <nav class="category-strip" aria-label="<?= e(__('Menu categories')) ?>">
            <a class="category-chip is-active" href="<?= e(url('/menu')) ?>">
                <span><?= icon('dashboard') ?></span><?= e(__('All')) ?>
            </a>
            <?php foreach ($categories as $category): ?>
                <a class="category-chip" href="<?= e(url('/menu?category=' . $category['id'])) ?>">
                    <span><?= icon('cup') ?></span><?= e($category['name']) ?>
                </a>
            <?php endforeach; ?>
        </nav>
    </section>
<?php endif; ?>

<section class="home-section">
    <div class="section-heading">
        <h2><?= e(__('How are you ordering?')) ?></h2>
    </div>
    <div class="choice-cards">
    <a class="choice-card<?= \App\Core\Session::get('ordering_table') !== null || $tableFromLink !== null ? ' is-selected' : '' ?>" href="<?= e(url('/menu?mode=table')) ?>">
        <?= icon('table', 'choice-icon') ?>
        <strong><?= e(__('At my table')) ?></strong>
        <span><?= e(__('We bring it to your table')) ?></span>
    </a>
    <a class="choice-card" href="<?= e(url('/menu?mode=counter')) ?>">
        <?= icon('counter', 'choice-icon') ?>
        <strong><?= e(__('At the counter')) ?></strong>
        <span><?= e(__('Collect when ready')) ?></span>
    </a>
    </div>
</section>

<nav class="account-grid" aria-label="<?= e(__('Your account')) ?>">
    <a class="account-card" href="<?= e(url('/wallet')) ?>">
        <?= icon('card') ?><strong><?= e(__('Wallet')) ?></strong><span><?= e(money($walletBalance)) ?></span>
    </a>
    <a class="account-card" href="<?= e(url('/notifications')) ?>">
        <?= icon('bell') ?><strong><?= e(__('Notifications')) ?></strong>
        <span><?= $unreadNotifications > 0 ? e($unreadNotifications) . ' ' . e(__('unread')) : e(__('All read')) ?></span>
        <?php if ($unreadNotifications > 0): ?><span class="count-bubble count-bubble--alert"><?= e($unreadNotifications) ?></span><?php endif; ?>
    </a>
    <a class="account-card" href="<?= e(url('/favourites')) ?>">
        <?= icon('cup') ?><strong><?= e(__('Favourites')) ?></strong><span><?= e($favouriteCount) ?> <?= e(__('saved')) ?></span>
    </a>
    <a class="account-card" href="<?= e(url('/groups')) ?>">
        <?= icon('user') ?><strong><?= e(__('Group orders')) ?></strong><span><?= e(__('Order with friends')) ?></span>
    </a>
    <a class="account-card" href="<?= e(url('/loyalty')) ?>">
        <?= icon('receipt') ?><strong><?= e(__('Loyalty points')) ?></strong><span><?= e($loyaltyPoints) ?> <?= e(__('points')) ?></span>
    </a>
    <form method="post" action="<?= e(url('/language')) ?>" class="account-card account-card--form">
        <?= csrf_field() ?>
        <?= icon('chat') ?>
        <strong><?= e(__('Language')) ?></strong>
        <span class="language-switch">
            <button type="submit" name="language" value="en" class="btn btn--ghost btn--small<?= \App\Core\I18n::locale() === 'en' ? ' is-active' : '' ?>">English</button>
            <button type="submit" name="language" value="ur" class="btn btn--ghost btn--small<?= \App\Core\I18n::locale() === 'ur' ? ' is-active' : '' ?>">اردو</button>
        </span>
    </form>
</nav>

<?php if ($lastOrder !== null): ?>
    <section class="card">
        <div class="row-between"><h2><?= e(__('Order again')) ?></h2><span class="muted"><?= e($lastOrder['number']) ?></span></div>
        <p class="muted"><?= e(__('From')) ?> <?= e(\App\Core\Clock::date($lastOrder['created_at'])) ?> · <?= e(money($lastOrder['total_paisa'])) ?></p>
        <form method="post" action="<?= e(url('/orders/' . $lastOrder['public_id'] . '/reorder')) ?>">
            <?= csrf_field() ?>
            <button class="btn btn--primary btn--block"><?= e(__('Reorder in one tap')) ?></button>
        </form>
    </section>
<?php endif; ?>

<?php if ($combos !== []): ?>
    <section>
        <h2 class="section-title"><?= e(__('Combos')) ?></h2>
        <div class="popular-row">
            <?php foreach ($combos as $combo): ?>
                <a class="popular-card" href="<?= e(url('/menu/combos/' . $combo['id'])) ?>">
                    <span class="popular-thumb"><?= icon('box') ?></span>
                    <strong><?= e(\App\Services\MenuService::displayName($combo)) ?></strong>
                    <span><?= e(money($combo['price_paisa'])) ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<section class="home-section">
    <div class="section-heading">
        <h2><?= e(__('Popular today')) ?></h2>
        <a href="<?= e(url('/menu')) ?>"><?= e(__('View all')) ?> <?= icon('menu') ?></a>
    </div>
    <div class="popular-row">
        <?php foreach ($popular as $item): ?>
            <a class="popular-card" href="<?= e(url('/menu/items/' . $item['id'])) ?>">
                <?php if (image_url($item['thumb_path'] ?? $item['image_path'] ?? null) !== null): ?>
                    <img class="popular-thumb" src="<?= e(image_url($item['thumb_path'] ?? $item['image_path'])) ?>" alt="">
                <?php else: ?>
                    <span class="popular-thumb popular-thumb--icon"><?= icon('cup') ?></span>
                <?php endif; ?>
                <span class="popular-card__category"><?= e($item['category_name']) ?></span>
                <strong><?= e(\App\Services\MenuService::displayName($item)) ?></strong>
                <span class="popular-card__price"><?= e(money($item['price_paisa'])) ?></span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
