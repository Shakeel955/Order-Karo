<?php
declare(strict_types=1);

use App\Core\App;
use App\Core\Auth;

/** Shared head: charset, viewport, design-system CSS and the page title. */
?>
<!doctype html>
<html lang="<?= e(\App\Core\I18n::locale()) ?>" dir="<?= \App\Core\I18n::isRtl() ? 'rtl' : 'ltr' ?>" data-base="<?= e(\App\Core\App::basePath()) ?>" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title ?? 'Order Karo') ?></title>
<link rel="icon" href="<?= e(asset('img/favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(asset('css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/components.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/modern.css')) ?>">
</head>
<body>
<?php $toast = \App\Core\Session::flashes()['toast'] ?? null; ?>
<?php if ($toast !== null): ?>
    <div class="toast toast--<?= e($toast['type'] ?? 'info') ?>" role="status"><?= icon($toast['type'] === 'error' ? 'alert-circle' : 'check-circle') ?> <span><?= e($toast['message'] ?? '') ?></span></div>
<?php endif; ?>
<?= $content ?? '' ?>
<script src="<?= e(asset('js/ui/app.js')) ?>"></script>
<?= $scripts ?? '' ?>
</body>
</html>
