<?php
/** Admin dashboard: ReportService::dashboard() numbers, each linking to its source screen. */
$greeting = $greeting ?? 'Dashboard';
$today = $today ?? '';
$d = $dashboard ?? [];
$statusCounts = $statusCounts ?? ($d['orders_by_status'] ?? []);
$perHour = $perHour ?? array_fill(0, 24, 0);
$attention = $attention ?? [];
$lastBackup = $lastBackup ?? null;
$backupStale = $backupStale ?? true;
$peak = max($perHour ?: [0]);
$cards = [
    ['/admin/payments?status=paid', 'Sales today (paid orders)', money($d['sales_paisa'] ?? 0), ($d['orders_today'] ?? 0) . ' orders placed today'],
    ['/admin/payments?method=cash&status=paid', 'Cash collected today', money($d['cash_paisa'] ?? 0), 'At the counter today'],
    ['/admin/payments?status=paid', 'Online + bank today', money($d['online_paisa'] ?? 0), 'Confirmed today'],
    ['/admin/finance/wallets', 'Wallet top-ups today', money($d['wallet_topups_paisa'] ?? 0), 'Student wallet credits'],
    ['/admin/finance/shifts', 'Open shifts', (string) ($d['open_shifts'] ?? 0), ($d['flagged_shifts'] ?? 0) . ' flagged differences today'],
    ['/admin/approvals', 'Approvals waiting', (string) ($d['approvals_waiting'] ?? 0), 'Need a second Admin'],
    ['/admin/payments?status=pending_verification', 'Pending verification', (string) ($d['pending_verifications'] ?? 0), 'Gateway result not known yet'],
    ['/admin/stock', 'Low stock items', (string) ($d['low_stock'] ?? 0), ($d['pending_purchase_orders'] ?? 0) . ' purchase orders open'],
    ['/admin/orders', 'Stock problems', (string) ($d['stock_problems'] ?? 0), 'Active orders short of stock'],
    ['/admin/feedback?flagged=1', 'Flagged feedback', (string) ($d['flagged_feedback'] ?? 0), 'Low ratings to look at'],
    ['/admin/insights', 'New fraud flags', (string) ($d['fraud_flags'] ?? 0), 'Waiting for review'],
    ['/admin/notifications', 'Unread notifications', (string) ($d['unread_notifications'] ?? 0), 'Admin notification centre'],
];
?>
<div class="page-head">
    <div><h1><?= e($greeting) ?></h1><p class="muted"><?= e($today) ?> · Today’s numbers, each from its source screen</p></div>
    <div class="page-actions">
        <a class="btn btn--primary" href="<?= e(url('/admin/orders')) ?>">Live orders</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/finance')) ?>">Finance</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/reports')) ?>">Reports</a>
    </div>
</div>

<div class="stat-grid">
    <?php foreach ($cards as [$link, $label, $value, $note]): ?>
        <a class="stat-card" href="<?= e(url($link)) ?>">
            <span class="stat-label"><?= e($label) ?></span>
            <span class="stat-value"><?= e($value) ?></span>
            <span class="stat-note"><?= e($note) ?></span>
        </a>
    <?php endforeach; ?>
    <a class="stat-card" href="<?= e(url('/admin/backups')) ?>">
        <span class="stat-label">Last backup</span>
        <span class="stat-value"><?= $lastBackup !== null ? e(\App\Core\Clock::time($lastBackup['finished_at'])) : 'None' ?></span>
        <span class="stat-note"><?= $backupStale ? 'Needs attention — over 26 hours or never' : e($lastBackup['file_name']) ?></span>
    </a>
</div>

<div class="admin-panels with-side">
    <section class="card stack">
        <h2>Orders by status today</h2>
        <div class="filter-row">
            <?php foreach (['scheduled', 'placed', 'awaiting_payment', 'confirmed', 'preparing', 'ready', 'completed', 'cancelled', 'refunded'] as $status): ?>
                <a class="filter-chip" href="<?= e(url('/admin/orders?status=' . $status)) ?>">
                    <?= e(status_label($status)) ?> · <?= e($statusCounts[$status] ?? 0) ?>
                </a>
            <?php endforeach; ?>
        </div>
        <h2>Orders per hour</h2>
        <?php if ($peak === 0): ?>
            <p class="muted">No orders yet today.</p>
        <?php else: ?>
            <div class="bar-chart" role="img" aria-label="Orders per hour today, peak <?= e($peak) ?>">
                <?php foreach ($perHour as $hour => $count): ?>
                    <div class="bar<?= $count === $peak && $count > 0 ? ' is-peak' : '' ?>" style="height: <?= $peak > 0 ? max(4, (int) round($count / $peak * 100)) : 4 ?>%"
                         title="<?= e(sprintf('%02d:00', $hour)) ?> — <?= e($count) ?> orders"></div>
                <?php endforeach; ?>
            </div>
            <div class="bar-labels"><span>00:00</span><span>06:00</span><span>12:00</span><span>18:00</span><span>23:00</span></div>
            <p class="muted">Peak hour: <?= e($peak) ?> order<?= $peak === 1 ? '' : 's' ?>.</p>
        <?php endif; ?>
    </section>
    <aside class="card side-panel stack">
        <h2>Needs your attention</h2>
        <?php if ($attention === []): ?>
            <p class="muted"><?= icon('check-circle') ?> Nothing needs attention right now.</p>
        <?php endif; ?>
        <?php foreach ($attention as $item): ?>
            <div class="row-between">
                <span><?= icon($item['icon']) ?> <?= e($item['text']) ?></span>
                <a href="<?= e(url($item['link'])) ?>"><?= e($item['action']) ?></a>
            </div>
        <?php endforeach; ?>
    </aside>
</div>
