<?php
use App\Core\Auth;
use App\Core\Session;

/**
 * Staff layout for the counter, kitchen and table screens: a slim top bar with the user,
 * the connection indicator and the live sound/mute control.
 */
$user = $auth;
$flashes = Session::flashes();
$toast = $flashes['toast'] ?? null;
?>
<!doctype html>
<html lang="en" dir="ltr" data-base="<?= e(\App\Core\App::basePath()) ?>" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title ?? 'Order Karo') ?></title>
<?= partial('partials/brand-head') ?>
<link rel="stylesheet" href="<?= e(asset('css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/components.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/staff.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/modern.css')) ?>">
</head>
<body class="staff-page">
<a class="skip-link" href="#main"><?= e(__('Skip to main content')) ?></a>
<header class="staff-bar">
    <h1 class="staff-title"><?= e($screenTitle ?? 'Order Karo') ?></h1>
    <span class="connection" id="connection" data-state="on" role="status"><?= icon('wifi') ?> <span>Connected</span></span>
    <button type="button" class="btn btn--ghost btn--small" id="sound-toggle" aria-pressed="false">Sound: on</button>
    <?php if (!empty($barExtra)): ?><?= $barExtra ?><?php endif; ?>
    <nav class="staff-nav" aria-label="Staff">
        <?php if ($user['role'] === 'order_taker'): ?>
            <a href="<?= e(url('/counter')) ?>">Queue</a>
            <a href="<?= e(url('/counter/orders/new')) ?>">New order</a>
            <a href="<?= e(url('/counter/cash')) ?>">Take cash</a>
            <a href="<?= e(url('/counter/menu')) ?>">Menu</a>
            <a href="<?= e(url('/counter/tables')) ?>">Tables</a>
            <a href="<?= e(url('/counter/shift')) ?>">Shift &amp; PIN</a>
            <a href="<?= e(url('/counter/offline')) ?>">Offline</a>
        <?php elseif ($user['role'] === 'kitchen_staff'): ?>
            <a href="<?= e(url('/kitchen')) ?>">Kitchen board</a>
            <a href="<?= e(url('/kitchen/stock')) ?>">Stock</a>
            <a href="<?= e(url('/kitchen/wastage')) ?>">Wastage</a>
        <?php endif; ?>
    </nav>
    <span class="staff-user"><?= e($user['full_name']) ?> · <?= e(Auth::roleName((string) $user['role'])) ?></span>
    <a class="btn btn--ghost btn--small" href="<?= e(url('/profile')) ?>">Profile</a>
    <form method="post" action="<?= e(url('/sign-out')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn--ghost btn--small">Sign out</button></form>
</header>
<main class="staff-main" id="main">
    <?php if ($toast !== null): ?>
        <div class="toast toast--<?= e($toast['type'] ?? 'info') ?>" role="status"><?= icon($toast['type'] === 'error' ? 'alert-circle' : 'check-circle') ?> <span><?= e($toast['message'] ?? '') ?></span></div>
    <?php endif; ?>
    <?= $content ?? '' ?>
</main>
<div id="staff-alerts" class="staff-alerts" aria-live="polite"></div>
<script src="<?= e(asset('js/ui/app.js')) ?>"></script>
<script src="<?= e(asset('js/staff.js')) ?>"></script>
<?= $scripts ?? '' ?>
</body>
</html>
