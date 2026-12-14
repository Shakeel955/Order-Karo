<?php
/** Wallet list with balances and loyalty points (P3-WAL-08). */
$wallets = $wallets ?? [];
$q = $q ?? '';
?>
<div class="page-head">
    <div><h1>Wallets</h1><p class="muted">Balances are the sum of each student’s add-only ledger.</p></div>
    <div class="page-actions"><a class="btn btn--ghost" href="<?= e(url('/admin/finance')) ?>">Finance</a></div>
</div>

<form class="filter-form" method="get" action="<?= e(url('/admin/finance/wallets')) ?>">
    <div class="field"><label for="wallet-q">Search</label>
        <input type="search" id="wallet-q" name="q" value="<?= e($q) ?>" placeholder="Name, student ID or mobile"></div>
    <button class="btn btn--primary btn--small">Search</button>
    <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/finance/wallets')) ?>">Clear</a>
</form>

<?php if ($wallets === []): ?><div class="empty"><p>No student wallets match.</p></div>
<?php else: ?>
<div class="table-wrap"><table class="table">
    <thead><tr><th>Student</th><th>Student ID</th><th>Class</th><th>Mobile</th><th class="num">Wallet balance</th><th class="num">Loyalty points</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($wallets as $wallet): ?>
        <tr>
            <td><strong><?= e($wallet['full_name']) ?></strong></td>
            <td><?= e($wallet['student_id'] ?? '—') ?></td>
            <td><?= e($wallet['class_name'] ?? '—') ?></td>
            <td><?= e(\App\Core\Phone::mask($wallet['mobile_number'] ?? null)) ?></td>
            <td class="num"><?= e(money($wallet['balance_paisa'])) ?></td>
            <td class="num"><?= e($wallet['loyalty_points']) ?></td>
            <td><a href="<?= e(url('/admin/finance/wallets/' . $wallet['id'])) ?>">Statement &amp; corrections</a> ·
                <a href="<?= e(url('/admin/users/' . $wallet['id'])) ?>">User</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table></div>
<?php endif; ?>
