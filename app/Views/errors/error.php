<?php use App\Core\App; ?>
<!doctype html>
<html lang="en" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($status ?? 500) ?> · Order Karo</title>
<?= partial('partials/brand-head') ?>
<link rel="stylesheet" href="<?= e(asset('css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/components.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="error-page">
<main class="error-card">
    <img src="<?= e(asset('brand/icon.svg')) ?>" alt="" width="48" height="48" style="border-radius:12px;margin-bottom:16px">
    <p class="error-code"><?= e((string) ($status ?? 500)) ?></p>
    <h1><?= e($title ?? match ((int) ($status ?? 500)) { 401 => 'Please sign in', 403 => 'No access to this screen', 404 => 'Page not found', 405 => 'Wrong request type', default => 'Something went wrong' }) ?></h1>
    <p><?= e($message ?? '') ?></p>
    <p><a class="btn btn--primary" href="<?= e(App::url('/')) ?>">Back to the start</a></p>
</main>
</body>
</html>
