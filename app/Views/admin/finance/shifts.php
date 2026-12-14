<?php
/** Shifts list with force-close for open shifts (P3-SHF-06). */
$shifts = $shifts ?? [];
$date = $date ?? '';
?>
<div class="page-head">
    <div><h1>Shifts</h1><p class="muted">Closed shifts cannot be reopened. Force-closing needs a reason.</p></div>
    <div class="page-actions"><a class="btn btn--ghost" href="<?= e(url('/admin/finance')) ?>">Finance</a></div>
</div>

<form class="filter-form" method="get" action="<?= e(url('/admin/finance/shifts')) ?>">
    <div class="field"><label for="shift-date">Opened on</label><input type="date" id="shift-date" name="date" value="<?= e($date) ?>"></div>
    <button class="btn btn--primary btn--small">Filter</button>
    <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/finance/shifts')) ?>">All shifts</a>
</form>

<?php if ($shifts === []): ?><div class="empty"><p>No shifts match.</p></div>
<?php else: ?>
<div class="table-wrap"><table class="table">
    <thead><tr><th>Shift</th><th>Order Taker</th><th>Status</th><th>Opened</th><th>Closed</th><th class="num">Float</th><th class="num">Expected</th><th class="num">Counted</th><th class="num">Difference</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($shifts as $shift): ?>
        <tr>
            <td><a href="<?= e(url('/admin/finance/shifts/' . $shift['id'] . '/report')) ?>"><strong>#<?= e($shift['id']) ?></strong></a></td>
            <td><?= e($shift['taker_name']) ?></td>
            <td><?= status_badge($shift['status']) ?><?= !empty($shift['flagged']) ? ' <span class="badge badge--amber">' . icon('alert-circle') . ' Difference flagged</span>' : '' ?>
                <?php if (!empty($shift['force_reason'])): ?><br><span class="muted"><?= e($shift['force_reason']) ?></span><?php endif; ?></td>
            <td><?= e(\App\Core\Clock::format($shift['opened_at'])) ?></td>
            <td><?= $shift['closed_at'] ? e(\App\Core\Clock::format($shift['closed_at'])) : '—' ?></td>
            <td class="num"><?= e(money($shift['opening_float_paisa'])) ?></td>
            <td class="num"><?= $shift['expected_cash_paisa'] === null ? '—' : e(money($shift['expected_cash_paisa'])) ?></td>
            <td class="num"><?= $shift['counted_cash_paisa'] === null ? '—' : e(money($shift['counted_cash_paisa'])) ?></td>
            <td class="num"><?= $shift['difference_paisa'] === null ? '—' : e(money($shift['difference_paisa'])) ?></td>
            <td>
                <a href="<?= e(url('/admin/finance/shifts/' . $shift['id'] . '/report')) ?>">Report</a>
                <?php if ($shift['status'] === 'open'): ?>
                <details><summary>Force-close</summary>
                    <form method="post" action="<?= e(url('/admin/finance/shifts/' . $shift['id'] . '/force-close')) ?>" class="stack-small"
                          onsubmit="return OK.confirmDialog('Force-close shift #<?= e($shift['id']) ?>? It cannot be reopened.')">
                        <?= csrf_field() ?>
                        <div class="field"><label>Reason * <input type="text" name="reason" required maxlength="300" placeholder="Taker left without closing"></label></div>
                        <div class="field"><label>Counted cash (Rs, blank = expected) <input type="text" name="counted_cash" inputmode="decimal"></label></div>
                        <button class="btn btn--danger btn--small">Force-close shift</button>
                    </form>
                </details>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php endif; ?>
