<?php
/** Accounting: P&L, trial balance, cash book for a date range. */
$pl = $pl ?? [];
$trial = $trial ?? [];
$cash = $cash ?? ['opening' => 0, 'rows' => [], 'closing' => 0];
$totalDebit = array_sum(array_map(fn ($r) => (int) $r['debit'], $trial));
$totalCredit = array_sum(array_map(fn ($r) => (int) $r['credit'], $trial));
?>
<div class="page-head">
    <div><h1>Accounting</h1><p class="muted">Built automatically from paid orders, refunds, wallet top-ups, expenses and goods received. Dates are in cafe time.</p></div>
    <div class="page-actions">
        <form method="post" action="<?= e(url('/admin/accounting/post')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn--secondary">Post new entries</button></form>
    </div>
</div>
<form method="get" class="search-form card">
    <label for="from">From</label><input type="date" id="from" name="from" value="<?= e($from) ?>">
    <label for="to">To</label><input type="date" id="to" name="to" value="<?= e($to) ?>">
    <button class="btn btn--primary">Show</button>
</form>

<section class="card stack">
    <h2>Profit and loss</h2>
    <dl class="statement">
        <div class="row-between"><dt>Sales (without tax)</dt><dd><?= e(money($pl['sales'])) ?></dd></div>
        <div class="row-between"><dt>Refunds</dt><dd>− <?= e(money($pl['refunds'])) ?></dd></div>
        <div class="row-between"><dt><strong>Net sales</strong></dt><dd><strong><?= e(money($pl['net_sales'])) ?></strong></dd></div>
        <div class="row-between"><dt>Expenses</dt><dd>− <?= e(money($pl['expenses'])) ?></dd></div>
        <div class="row-between"><dt><strong>Profit</strong></dt><dd><strong><?= e(money($pl['profit'])) ?></strong></dd></div>
    </dl>
</section>

<section class="card stack">
    <h2>Trial balance</h2>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Code</th><th>Account</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead>
        <tbody>
        <?php foreach ($trial as $r): ?>
            <tr><td><?= e($r['code']) ?></td><td><?= e($r['name']) ?></td><td class="num"><?= e(money((int) $r['debit'])) ?></td><td class="num"><?= e(money((int) $r['credit'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th colspan="2">Total</th><th class="num"><?= e(money($totalDebit)) ?></th><th class="num"><?= e(money($totalCredit)) ?></th></tr></tfoot>
    </table></div>
    <p class="muted"><?= $totalDebit === $totalCredit ? 'Debits equal credits: the books balance.' : 'Debits and credits differ. Contact support.' ?></p>
</section>

<section class="card stack">
    <h2>Cash book</h2>
    <p class="muted">Opening balance <?= e(money($cash['opening'])) ?> · Closing balance <strong><?= e(money($cash['closing'])) ?></strong></p>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Date</th><th>Details</th><th class="num">In</th><th class="num">Out</th><th class="num">Balance</th></tr></thead>
        <tbody>
        <?php foreach ($cash['rows'] as $r): ?>
            <tr><td><?= e($r['entry_date']) ?></td><td><?= e($r['memo']) ?></td>
                <td class="num"><?= (int) $r['debit_paisa'] ? e(money((int) $r['debit_paisa'])) : '' ?></td>
                <td class="num"><?= (int) $r['credit_paisa'] ? e(money((int) $r['credit_paisa'])) : '' ?></td>
                <td class="num"><?= e(money((int) $r['balance'])) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($cash['rows'] === []): ?><tr><td colspan="5" class="muted">No cash movements in this range.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
