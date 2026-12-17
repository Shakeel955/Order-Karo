<?php
use App\Core\Auth;
use App\Core\Session;

/**
 * Admin console layout: sidebar navigation by group, top search bar, notification badge.
 */
$user = $auth;
$flashes = Session::flashes();
$toast = $flashes['toast'] ?? null;
$active = $activeNav ?? 'dashboard';
$unread = (int) ($unreadNotifications ?? \App\Services\NotificationService::unreadCount());
$sections = [
    'Operations' => [
        'dashboard' => ['/admin', 'dashboard', 'Dashboard'],
        'live_orders' => ['/admin/orders', 'receipt', 'Live orders'],
        'payments' => ['/admin/payments', 'card', 'Payments'],
        'kitchen_board' => ['/admin/kitchen', 'flame', 'Kitchen board'],
        'stock' => ['/admin/stock', 'box', 'Stock'],
        'staff_hr' => ['/admin/staff-hr', 'users', 'Staff and payroll'],
        'campaigns' => ['/admin/campaigns', 'chat', 'Campaigns'],
        'accounting' => ['/admin/accounting', 'receipt', 'Accounting'],
        'margins' => ['/admin/margins', 'receipt', 'Food cost and margins'],
        'purchasing' => ['/admin/purchasing', 'archive', 'Purchasing'],
    ],
    'Money and control' => [
        'finance' => ['/admin/finance', 'wallet', 'Finance'],
        'approvals' => ['/admin/approvals', 'shield', 'Approvals'],
        'promotions' => ['/admin/promotions', 'cup', 'Promotions'],
        'reports' => ['/admin/reports', 'dashboard', 'Reports'],
    ],
    'Setup' => [
        'users' => ['/admin/users', 'users', 'Users and access'],
        'roles' => ['/admin/roles', 'shield', 'Custom roles'],
        'menu' => ['/admin/menu', 'menu', 'Menu and master data'],
        'tables' => ['/admin/tables', 'table', 'Tables'],
        'qr_sheet' => ['/admin/tables/qr-sheet', 'table', 'Table QR sheet'],
    ],
    'Insight and control' => [
        'insights' => ['/admin/insights', 'search', 'Insights'],
        'feedback' => ['/admin/feedback', 'chat', 'Feedback'],
        'messages' => ['/admin/messages', 'chat', 'Messages'],
        'audit' => ['/admin/audit', 'shield', 'Audit and security'],
        'notifications' => ['/admin/notifications', 'bell', 'Notifications'],
        'limits' => ['/admin/limits', 'dashboard', 'Limits and health'],
        'backups' => ['/admin/backups', 'archive', 'Backups'],
        'errors' => ['/admin/errors', 'alert-circle', 'Errors'],
        'security' => ['/admin/security', 'shield', 'Security'],
        'settings' => ['/admin/settings', 'settings', 'Settings'],
    ],
];
?>
<!doctype html>
<html lang="<?= e(\App\Core\I18n::locale()) ?>" dir="ltr" data-base="<?= e(\App\Core\App::basePath()) ?>" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title ?? 'Order Karo Admin') ?></title>
<?= partial('partials/brand-head') ?>
<link rel="stylesheet" href="<?= e(asset('css/tokens.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/components.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/admin.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('css/modern.css')) ?>">
</head>
<body class="admin-page">
<a class="skip-link" href="#main"><?= e(__('Skip to main content')) ?></a>
<aside class="admin-side">
    <div class="brand brand--side"><img class="brand-logo" src="<?= e(asset('brand/icon.svg')) ?>" alt="" width="28" height="28"><span class="brand-name">ORDER KARO</span></div>
    <nav class="side-nav" aria-label="Admin">
        <?php foreach ($sections as $group => $items): ?>
            <p class="side-nav__group"><?= e($group) ?></p>
            <?php foreach ($items as $key => [$path, $iconName, $label]): ?>
                <?php if (!\App\Services\PermissionService::allowsPath($user, $path)) continue; ?>
                <a href="<?= e(url($path)) ?>" class="side-nav__item<?= $active === $key ? ' is-active' : '' ?>" <?= $active === $key ? 'aria-current="page"' : '' ?>>
                    <?= icon($iconName) ?><span><?= e($label) ?></span>
                    <?php if ($key === 'notifications' && $unread > 0): ?><span class="badge badge--terracotta"><?= $unread ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>
</aside>
<div class="admin-body">
    <header class="admin-bar">
        <form class="search" role="search" action="<?= e(url('/admin/orders')) ?>"><input type="search" name="q" placeholder="Search orders, users, items" aria-label="Search"></form>
        <?php if ($toast !== null): ?>
            <div class="toast toast--<?= e($toast['type'] ?? 'info') ?>" role="status"><?= icon($toast['type'] === 'error' ? 'alert-circle' : 'check-circle') ?> <span><?= e($toast['message'] ?? '') ?></span></div>
        <?php endif; ?>
        <span class="admin-user"><span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $user['full_name'], 0, 2))) ?></span>
            <span><strong><?= e($user['full_name']) ?></strong><br><span class="muted">Admin</span></span></span>
        <form method="post" action="<?= e(url('/sign-out')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn--ghost btn--small">Sign out</button></form>
    </header>
    <main class="admin-main" id="main">
        <?= $content ?? '' ?>
    </main>
</div>
<script src="<?= e(asset('js/ui/app.js')) ?>"></script>
<script src="<?= e(asset('js/staff.js')) ?>"></script>
<?= $scripts ?? '' ?>
</body>
</html>
