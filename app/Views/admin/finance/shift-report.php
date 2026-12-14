<?php
/** Printable shift report (P3-SHF-05). */
$shift = $shift ?? [];
$totals = $totals ?? [];
?>
<div class="page-head">
    <div><h1>Shift #<?= e($shift['id']) ?> report <?= status_badge($shift['status'] ?? '') ?></h1>
    <p class="muted"><?= e($shift['taker_name'] ?? '') ?> · Opened <?= e(\App\Core\Clock::format($shift['opened_at'] ?? null)) ?>
    <?= !empty($shift['closed_at']) ? '· Closed ' . e(\App\Core\Clock::format($shift['closed_at'])) : '· Still open' ?></p></div>
    <div class="page-actions">
        <button class="btn btn--primary" type="button" onclick="window.print()">Print report</button>
        <a class="btn btn--ghost" href="<?= e(url('/admin/finance/shifts')) ?>">All shifts</a>
    </div>
</div>

<section class="card stack">
    <h2>Cash</h2>
    <div class="row-between"><span>Opening float</span><span><?= e(money($totals['opening_float_paisa'] ?? 0)) ?></span></div>
    <div class="row-between"><span>Cash order payments</span><span><?= e(money($totals['cash_payments_paisa'] ?? 0)) ?></span></div>
    <div class="row-between"><span>Cash wallet top-ups</span><span><?= e(money($totals['cash_topups_paisa'] ?? 0)) ?></span></div>
    <div class="row-between"><span>Cash refunds</span><span>− <?= e(money($totals['cash_refunds_paisa'] ?? 0)) ?></span></div>
    <div class="divider"></div>
    <div class="row-between"><strong>Expected cash</strong><strong><?= e(money($totals['expected_cash_paisa'] ?? 0)) ?></strong></div>
    <?php if (($shift['counted_cash_paisa'] ?? null) !== null): ?>
        <div class="row-between"><span>Counted cash</span><span><?= e(money($shift['counted_cash_paisa'])) ?></span></div>
        <div class="row-between"><strong>Difference</strong><strong><?= e(money($shift['difference_paisa'] ?? 0)) ?></strong>
        <?php if (!empty($shift['flagged'])): ?><span class="badge badge--amber"><?= icon('alert-circle') ?> Above threshold — flagged</span><?php endif; ?></div>
    <?php endif; ?>
    <?php if (!empty($shift['note'])): ?><p>Note: <?= e($shift['note']) ?></p><?php endif; ?>
    <?php if (!empty($shift['force_reason'])): ?><p>Force-close reason: <?= e($shift['force_reason']) ?></p><?php endif; ?>
    <p class="muted"><?= e($totals['order_count'] ?? 0) ?> paid orders · <?= e($totals['refund_count'] ?? 0) ?> completed refunds on this shift.</p>
</section>

<section class="card stack">
    <h2>Payments by method</h2>
    <?php if (empty($totals['by_method'])): ?><p class="muted">No paid payments on this shift.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Method</th><th class="num">Payments</th><th class="num">Total</th></tr></thead>
        <tbody>
        <?php foreach ($totals['by_method'] as $row): ?>
            <tr><td><?= e(payment_method_label($row['method'])) ?></td><td class="num"><?= e($row['payments']) ?></td><td class="num"><?= e(money($row['total_paisa'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>

<?php if (($shift['status'] ?? '') === 'open'): ?>
<section class="card stack">
    <h2>Force-close this shift</h2>
    <form method="post" action="<?= e(url('/admin/finance/shifts/' . $shift['id'] . '/force-close')) ?>" class="form-grid grid-2"
          onsubmit="return OK.confirmDialog('Force-close shift #<?= e($shift['id']) ?>? It cannot be reopened.')">
        <?= csrf_field() ?>
        <div class="field"><label for="fc-reason">Reason *</label><input type="text" id="fc-reason" name="reason" required maxlength="300"></div>
        <div class="field"><label for="fc-counted">Counted cash (Rs, blank = expected)</label><input type="text" id="fc-counted" name="counted_cash" inputmode="decimal"></div>
        <div><button class="btn btn--danger">Force-close shift</button></div>
    </form>
</section>
<?php endif; ?>
