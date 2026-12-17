<?php
/** Roster, hourly rates and monthly payroll sheet. */
$staff = $staff ?? [];
$roster = $roster ?? [];
$payroll = $payroll ?? [];
$total = array_sum(array_column($payroll, 'pay_paisa'));
?>
<div class="page-head"><div><h1>Staff and payroll</h1><p class="muted">Staff clock in and out from their Profile page. Hours times hourly rate gives the payroll sheet.</p></div></div>

<section class="card stack">
    <h2>Roster, next 14 days</h2>
    <form method="post" action="<?= e(url('/admin/staff-hr/roster')) ?>" class="search-form">
        <?= csrf_field() ?>
        <label for="r-user">Person</label>
        <select id="r-user" name="user_id" required><?php foreach ($staff as $s): ?><option value="<?= e($s['id']) ?>"><?= e($s['full_name']) ?></option><?php endforeach; ?></select>
        <label for="r-date">Date</label><input type="date" id="r-date" name="work_date" value="<?= e($today) ?>" required>
        <label for="r-start">From</label><input type="time" id="r-start" name="start_time" value="08:00" required>
        <label for="r-end">To</label><input type="time" id="r-end" name="end_time" value="16:00" required>
        <button class="btn btn--primary">Add shift</button>
    </form>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Date</th><th>Person</th><th>Shift</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($roster as $r): ?>
            <tr><td><?= e($r['work_date']) ?></td><td><?= e($r['full_name']) ?></td><td><?= e($r['start_time']) ?> – <?= e($r['end_time']) ?></td>
                <td><form method="post" action="<?= e(url('/admin/staff-hr/roster/' . $r['id'] . '/delete')) ?>" class="inline-form" data-confirm="Remove this shift?"><?= csrf_field() ?><button class="btn btn--ghost btn--small">Remove</button></form></td></tr>
        <?php endforeach; ?>
        <?php if ($roster === []): ?><tr><td colspan="4" class="muted">No shifts planned.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>

<section class="card stack">
    <h2>Payroll sheet</h2>
    <form method="get" class="search-form">
        <label for="month">Month</label><input type="month" id="month" name="month" value="<?= e($month) ?>">
        <button class="btn btn--secondary">Show</button>
        <a class="btn btn--primary" href="<?= e(url('/admin/staff-hr/payroll.csv?month=' . $month)) ?>">Download CSV</a>
    </form>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Person</th><th class="num">Hours</th><th class="num">Hourly rate</th><th class="num">Pay</th><th>Set rate (Rs/hour)</th></tr></thead>
        <tbody>
        <?php foreach ($payroll as $i => $r): ?>
            <tr><td><?= e($r['name']) ?> <span class="muted">· <?= e($r['role']) ?></span></td><td class="num"><?= e($r['hours']) ?></td>
                <td class="num"><?= e(money($r['rate_paisa'])) ?></td><td class="num"><?= e(money($r['pay_paisa'])) ?></td>
                <td><form method="post" action="<?= e(url('/admin/staff-hr/' . $staff[$i]['id'] . '/rate')) ?>" class="inline-form"><?= csrf_field() ?>
                    <input type="number" name="rate" min="0" step="1" style="width:6rem" aria-label="Hourly rate for <?= e($r['name']) ?>" value="<?= e(\App\Core\Money::toInput($r['rate_paisa'])) ?>">
                    <button class="btn btn--ghost btn--small">Save</button></form></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><th>Total</th><th></th><th></th><th class="num"><?= e(money($total)) ?></th><th></th></tr></tfoot>
    </table></div>
</section>
