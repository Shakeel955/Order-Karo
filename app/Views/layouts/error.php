<?php
/** Minimal layout for error templates rendered through Controller::view(). */
?>
<!doctype html>
<html lang="<?= e(\App\Core\I18n::locale()) ?>" dir="ltr" data-base="<?= e(\App\Core\App::basePath()) ?>" data-theme="light">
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
<body class="error-page">
<main class="error-card">
    <?= $content ?? '' ?>
    <p><a class="btn btn--primary" href="<?= e(url('/')) ?>">Back to the start</a></p>
</main>
<script src="<?= e(asset('js/ui/app.js')) ?>"></script>
</body>
</html>
