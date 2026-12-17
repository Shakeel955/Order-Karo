<?php
use App\Core\Auth;
use App\Core\Session;

/** Customer app layout: phone-first, bottom navigation, hero header. */
$user = $auth;
$flashes = Session::flashes();
$toast = $flashes['toast'] ?? null;
$active = $activeNav ?? 'home';
$unreadNotifications = 0;
$cartCount = 0;
$walletBalance = null;
if (($user['role'] ?? '') === 'customer') {
    try {
        $unreadNotifications = \App\Services\NotificationService::unreadCountForUser((int) $user['id']);
        $cartCount = \App\Services\CartService::count((int) $user['id']);
        $walletBalance = \App\Services\WalletService::balance((int) $user['id']);
    } catch (\Throwable) {
        // Badges are decoration; the page itself must still render.
    }
}
$nav = [
    'home' => ['/home', 'home', __('Home')],
    'menu' => ['/menu', 'menu', __('Menu')],
    'orders' => ['/orders', 'receipt', __('Orders')],
    'cart' => ['/cart', 'box', __('Cart')],
    'profile' => ['/profile', 'user', __('Profile')],
];
?>
<!doctype html>
<html class="surface-<?= e(\App\Core\Surface::name()) ?>" lang="<?= e(\App\Core\I18n::locale()) ?>" dir="<?= \App\Core\I18n::isRtl() ? 'rtl' : 'ltr' ?>" data-base="<?= e(\App\Core\App::basePath()) ?>" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title ?? 'Order Karo') ?></title>
<?= partial('partials/brand-head') ?>
<link rel="stylesheet" href="<?= e(asset('css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/components.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/modern.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/customer.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/customer-web.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/customer-app.css')) ?>">
</head>
<body class="customer-page">
<a class="skip-link" href="#main"><?= e(__('Skip to main content')) ?></a>
<div class="customer-hero">
    <div class="brand"><img class="brand-logo" src="<?= e(asset('brand/icon.svg')) ?>" alt="" width="28" height="28"><span class="brand-name">ORDER KARO</span></div>
    <div class="hero-mobile-actions" aria-label="<?= e(__('Quick actions')) ?>">
        <a class="hero-icon" href="<?= e(url('/notifications')) ?>" aria-label="<?= e(__('Notifications')) ?>">
            <?= icon('bell') ?>
            <?php if ($unreadNotifications > 0): ?><span class="count-bubble count-bubble--alert"><?= e($unreadNotifications) ?></span><?php endif; ?>
        </a>
        <a class="hero-icon" href="<?= e(url('/cart')) ?>" aria-label="<?= e(__('Cart')) ?>">
            <?= icon('box') ?>
            <?php if ($cartCount > 0): ?><span class="count-bubble"><?= e($cartCount) ?></span><?php endif; ?>
        </a>
    </div>
    <div class="hero-copy">
        <h1 class="hero-title"><?= e($heroTitle ?? \App\Core\Clock::greeting() . ', ' . explode(' ', (string) ($user['full_name'] ?? ''))[0]) ?></h1>
        <p class="hero-sub"><?= e($heroSub ?? __('What would you like today?')) ?></p>
    </div>
    <?php if (($user['role'] ?? '') === 'customer'): ?>
        <nav class="hero-actions" aria-label="<?= e(__('Your account')) ?>">
            <a href="<?= e(url('/wallet')) ?>"><?= icon('card') ?> <?= e(__('Wallet')) ?><?php if ($walletBalance !== null): ?> · <?= e(money($walletBalance)) ?><?php endif; ?></a>
            <a href="<?= e(url('/notifications')) ?>"><?= icon('bell') ?> <?= e(__('Notifications')) ?><?php if ($unreadNotifications > 0): ?> <span class="count-bubble count-bubble--alert"><?= e($unreadNotifications) ?></span><?php endif; ?></a>
            <a href="<?= e(url('/favourites')) ?>"><?= e(__('Favourites')) ?></a>
            <a href="<?= e(url('/groups')) ?>"><?= e(__('Groups')) ?></a>
            <a href="<?= e(url('/loyalty')) ?>"><?= e(__('Loyalty')) ?></a>
            <form method="post" action="<?= e(url('/language')) ?>" class="inline-form language-switch">
                <?= csrf_field() ?>
                <button type="submit" name="language" value="en" class="<?= \App\Core\I18n::locale() === 'en' ? 'is-active' : '' ?>">English</button>
                <button type="submit" name="language" value="ur" class="<?= \App\Core\I18n::locale() === 'ur' ? 'is-active' : '' ?>">اردو</button>
            </form>
        </nav>
    <?php endif; ?>
</div>
<main class="customer-main" id="main">
    <?php if (($user['role'] ?? '') === 'customer'): ?><?= partial('partials/get-app', ['variant' => 'banner']) ?><?= partial('partials/update-notice') ?><?php endif; ?>
    <?php if ($toast !== null): ?>
        <div class="toast toast--<?= e($toast['type'] ?? 'info') ?>" role="status"><?= icon($toast['type'] === 'error' ? 'alert-circle' : 'check-circle') ?> <span><?= e($toast['message'] ?? '') ?></span></div>
    <?php endif; ?>
    <?= $content ?? '' ?>
</main>
<nav class="bottom-nav" aria-label="Main">
    <?php foreach ($nav as $key => [$path, $iconName, $label]): ?>
        <a href="<?= e(url($path)) ?>" class="bottom-nav__item<?= $active === $key ? ' is-active' : '' ?>" <?= $active === $key ? 'aria-current="page"' : '' ?>>
            <?= icon($iconName) ?><span><?= e($label) ?><?php if ($key === 'cart' && $cartCount > 0): ?> <span class="count-bubble"><?= e($cartCount) ?></span><?php endif; ?><?php if ($key === 'profile' && $unreadNotifications > 0): ?> <span class="count-bubble count-bubble--alert"><?= e($unreadNotifications) ?></span><?php endif; ?></span>
        </a>
    <?php endforeach; ?>
</nav>
<script src="<?= e(asset('js/ui/app.js')) ?>"></script>
<script src="<?= e(asset('js/customer.js')) ?>"></script>
<?= $scripts ?? '' ?>
</body>
</html>
