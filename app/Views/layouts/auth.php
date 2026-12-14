<?php
use App\Core\App;
use App\Core\Auth;
use App\Core\Session;

/**
 * Layout for the sign-in, sign-up and password pages: a mobile-first centred card
 * with the cafe header, matching the mockups.
 */
$flashes = Session::flashes();
$toast = $flashes['toast'] ?? null;
?>
<!doctype html>
<html lang="<?= e(\App\Core\I18n::locale()) ?>" dir="<?= \App\Core\I18n::isRtl() ? 'rtl' : 'ltr' ?>" data-base="<?= e(\App\Core\App::basePath()) ?>" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title ?? 'Sign in · Order Karo') ?></title>
<link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/components.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/auth.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/modern.css')) ?>">
</head>
<body class="auth-page">
<div class="auth-shell">
    <aside class="auth-aside" aria-label="Order Karo">
        <div class="brand"><span class="brand-mark" aria-hidden="true"><svg viewBox="0 0 48 48"><use href="<?= e(asset('img/icons.svg')) ?>#cup"></use></svg></span><span class="brand-name">ORDER KARO</span></div>
        <div class="aside-copy">
            <p class="aside-kicker">Campus cafe</p>
            <h1><?= e($heroTitle ?? __('Welcome back')) ?></h1>
            <p><?= e($heroSub ?? __('Sign in to order from your table or the counter.')) ?></p>
        </div>
        <div class="aside-details" aria-label="Service highlights">
            <span><b>01</b> Quick ordering</span>
            <span><b>02</b> Live order updates</span>
            <span><b>03</b> Secure payments</span>
        </div>
    </aside>
    <main class="auth-main" id="main">
        <nav class="auth-language" aria-label="<?= e(__('Language')) ?>">
            <a href="?lang=en" class="<?= \App\Core\I18n::locale() === 'en' ? 'is-active' : '' ?>">English</a>
            <a href="?lang=ur" class="<?= \App\Core\I18n::locale() === 'ur' ? 'is-active' : '' ?>">اردو</a>
        </nav>
        <div class="auth-content">
            <?php if ($toast !== null): ?>
                <div class="toast toast--<?= e($toast['type'] ?? 'info') ?>" role="status"><?= icon($toast['type'] === 'error' ? 'alert-circle' : 'check-circle') ?> <span><?= e($toast['message'] ?? '') ?></span></div>
            <?php endif; ?>
            <?= $content ?? '' ?>
        </div>
    </main>
</div>
<script src="<?= e(asset('js/ui/app.js')) ?>"></script>
</body>
</html>
