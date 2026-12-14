<?php
/** Daily reconciliation: expected totals per method, shifts, online and wallet lines (P3-REC). */
$date = $date ?? \App\Core\Clock::today();
$today = $today ?? \App\Core\Clock::today();
$reconciliation = $reconciliation ?? ['methods' => [], 'shifts' => [], 'online' => [], 'wallet' => [], 'closing' => null, 'locked' => false];
$expectedTotal = array_sum(array_map(fn (array $m) => (int) $m['expected_paisa'], $reconciliation['methods']));
?>
<div class="page-head">
    <div><h1>Daily reconciliation</h1><p class="muted"><?= e($date) ?><?= !empty($reconciliation['locked']) ? ' · <span class="badge badge--slate">Locked</span>' : '' ?></p></div>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/finance/reconciliation/online.csv?date=' . $date)) ?>">Online payments CSV</a>
        <a class="btn btn--ghost" href="<?= e(url('/admin/finance')) ?>">Finance</a>
    </div>
</div>

<form class="filter-form" method="get" action="<?= e(url('/admin/finance/reconciliation')) ?>">
    <div class="field"><label for="rec-date">Date</label><input type="date" id="rec-date" name="date" value="<?= e($date) ?>"></div>
    <button class="btn btn--primary btn--small">Show day</button>
</form>

<section class="card stack">
    <h2>Expected by payment method</h2>
    <?php if ($reconciliation['methods'] === []): ?><p class="muted">No paid payments on this day.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Method</th><th>Gateway</th><th class="num">Payments</th><th class="num">Expected</th></tr></thead>
        <tbody>
        <?php foreach ($reconciliation['methods'] as $method): ?>
            <tr><td><?= e(payment_method_label($method['method'])) ?></td><td><?= e($method['gateway'] ?: '—') ?></td>
            <td class="num"><?= e($method['payments']) ?></td><td class="num"><?= e(money($method['expected_paisa'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th colspan="3">Total expected</th><th class="num"><?= e(money($expectedTotal)) ?></th></tr></tfoot>
    </table></div>
    <?php endif; ?>
</section>

<section class="card stack">
    <h2>Shifts opened this day</h2>
    <?php if ($reconciliation['shifts'] === []): ?><p class="muted">No shifts opened on this day.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Shift</th><th>Order Taker</th><th>Status</th><th class="num">Expected cash</th><th class="num">Counted</th><th class="num">Variance</th></tr></thead>
        <tbody>
        <?php foreach ($reconciliation['shifts'] as $shift): ?>
            <tr>
                <td><a href="<?= e(url('/admin/finance/shifts/' . $shift['id'] . '/report')) ?>">#<?= e($shift['id']) ?></a></td>
                <td><?= e($shift['taker_name']) ?></td>
                <td><?= status_badge($shift['status']) ?><?= !empty($shift['flagged']) ? ' <span class="badge badge--amber">Flagged</span>' : '' ?></td>
                <td class="num"><?= e(money($shift['expected_cash_paisa'] ?? 0)) ?></td>
                <td class="num"><?= $shift['counted_cash_paisa'] === null ? '—' : e(money($shift['counted_cash_paisa'])) ?></td>
                <td class="num"><?= ($shift['variance_paisa'] ?? null) === null ? '—' : e(money($shift['variance_paisa'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<div class="admin-panels with-side">
    <section class="card stack">
        <h2>Online payments</h2>
        <?php if ($reconciliation['online'] === []): ?><p class="muted">No online payments this day.</p>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Gateway reference</th><th>Method</th><th>Order</th><th class="num">Amount</th><th>Confirmed</th></tr></thead>
            <tbody>
            <?php foreach ($reconciliation['online'] as $row): ?>
                <tr><td><?= e($row['gateway_reference'] ?? '—') ?></td><td><?= e(payment_method_label($row['method'])) ?></td>
                <td><?= e($row['order_number'] ?? '—') ?></td><td class="num"><?= e(money($row['amount_paisa'])) ?></td>
                <td><?= e(\App\Core\Clock::format($row['confirmed_at'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </section>
    <section class="card stack">
        <h2>Wallet movements</h2>
        <?php if ($reconciliation['wallet'] === []): ?><p class="muted">No wallet movements this day.</p>
        <?php else: ?>
        <div class="table-wrap"><table class="table">
            <thead><tr><th>Student</th><th>Type</th><th class="num">Amount</th><th>Order</th><th>When</th></tr></thead>
            <tbody>
            <?php foreach ($reconciliation['wallet'] as $row): ?>
                <tr><td><?= e($row['full_name']) ?></td><td><?= e(ucfirst(str_replace('_', ' ', (string) $row['type']))) ?></td>
                <td class="num"><?= e(money($row['amount_paisa'])) ?></td><td><?= e($row['order_number'] ?? '—') ?></td>
                <td><?= e(\App\Core\Clock::format($row['created_at'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </section>
</div>

<section class="card stack">
    <h2>Lock this day</h2>
    <?php if (!empty($reconciliation['locked'])): ?>
        <p><?= icon('check-circle') ?> Locked <?= e(\App\Core\Clock::format($reconciliation['closing']['locked_at'])) ?>.
        <?= !empty($reconciliation['closing']['note']) ? 'Note: ' . e($reconciliation['closing']['note']) : '' ?>
        Corrections are new entries dated today that refer to this day.</p>
    <?php elseif ($date >= $today): ?>
        <p class="muted">Only a past day can be locked. Today is still trading — pick an earlier date above.</p>
    <?php else: ?>
        <p class="muted">Locking freezes this day: expenses dated <?= e($date) ?> can no longer be added, edited or deleted.</p>
        <form method="post" action="<?= e(url('/admin/finance/reconciliation/lock')) ?>" class="form-grid grid-2"
              onsubmit="return OK.confirmDialog('Lock <?= e($date) ?>? This cannot be undone.')">
            <?= csrf_field() ?>
            <input type="hidden" name="date" value="<?= e($date) ?>">
            <div class="field"><label for="lock-note">Note (optional)</label><input type="text" id="lock-note" name="note" maxlength="300" placeholder="Counted and agreed with bank statement"></div>
            <div><button class="btn btn--primary">Lock <?= e($date) ?></button></div>
        </form>
    <?php endif; ?>
</section>
