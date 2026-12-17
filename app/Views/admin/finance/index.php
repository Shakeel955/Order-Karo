<?php
/** Finance home: profit summary, expenses, categories, shift and wallet summaries (P3-EXP). */
$expenses = $expenses ?? [];
$categories = $categories ?? [];
$profit = $profit ?? [];
$shifts = $shifts ?? [];
$wallets = $wallets ?? [];
$from = $from ?? null;
$to = $to ?? null;
$today = $today ?? \App\Core\Clock::today();
$activeCategories = array_filter($categories, fn (array $c) => (int) $c['is_active']);
$walletTotal = array_sum(array_map(fn (array $w) => (int) $w['balance_paisa'], $wallets));
$openShifts = count(array_filter($shifts, fn (array $s) => $s['status'] === 'open'));
?>
<div class="page-head">
    <div><h1>Finance</h1><p class="muted">Expenses, profit, reconciliation, shifts and wallets.</p></div>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/finance/reconciliation')) ?>">Daily reconciliation</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/finance/shifts')) ?>">Shifts</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/finance/wallets')) ?>">Wallets</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/reports/profit')) ?>">Profit report</a>
    </div>
</div>

<div class="stat-grid">
    <?php foreach (['day' => 'Profit today', 'week' => 'Profit this week', 'month' => 'Profit this month'] as $period => $label): ?>
        <?php $p = $profit[$period] ?? []; ?>
        <div class="stat-card">
            <span class="stat-label"><?= e($label) ?> · <?= e($p['label'] ?? '') ?></span>
            <span class="stat-value"><?= e(money($p['profit_paisa'] ?? 0)) ?></span>
            <span class="stat-note">Net sales <?= e(money($p['net_sales_paisa'] ?? 0)) ?> − expenses <?= e(money($p['expenses_paisa'] ?? 0)) ?>
            (sales <?= e(money($p['sales_paisa'] ?? 0)) ?>, refunds <?= e(money($p['refunds_paisa'] ?? 0)) ?>, tax <?= e(money($p['tax_paisa'] ?? 0)) ?>)</span>
        </div>
    <?php endforeach; ?>
    <a class="stat-card" href="<?= e(url('/admin/finance/shifts')) ?>">
        <span class="stat-label">Open shifts</span><span class="stat-value"><?= e($openShifts) ?></span>
        <span class="stat-note">Force-close and shift reports</span>
    </a>
    <a class="stat-card" href="<?= e(url('/admin/finance/wallets')) ?>">
        <span class="stat-label">Wallet balances held</span><span class="stat-value"><?= e(money($walletTotal)) ?></span>
        <span class="stat-note"><?= e(count($wallets)) ?> student wallets</span>
    </a>
</div>

<section class="card stack" id="expenses">
    <h2>Expenses</h2>
    <form class="filter-form" method="get" action="<?= e(url('/admin/finance')) ?>">
        <div class="field"><label for="exp-from">From</label><input type="date" id="exp-from" name="from" value="<?= e($from ?? '') ?>"></div>
        <div class="field"><label for="exp-to">To</label><input type="date" id="exp-to" name="to" value="<?= e($to ?? '') ?>"></div>
        <button class="btn btn--primary btn--small">Filter expenses</button>
        <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/finance')) ?>">Clear</a>
    </form>

    <?php if ($expenses === []): ?><div class="empty"><p>No expenses in this period.</p></div>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Date</th><th>Category</th><th>Payee / description</th><th class="num">Amount</th><th>Receipt</th><th>Recorded by</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($expenses as $expense): ?>
            <tr>
                <td><?= e($expense['expense_date']) ?></td>
                <td><?= e($expense['category_name']) ?></td>
                <td><?= e($expense['payee'] ?? '') ?><?= !empty($expense['description']) ? '<br><span class="muted">' . e($expense['description']) . '</span>' : '' ?></td>
                <td class="num"><?= e(money($expense['amount_paisa'])) ?></td>
                <td><?php if (!empty($expense['receipt_path'])): ?><a href="<?= e(str_starts_with((string) $expense['receipt_path'], 'receipts/') ? url('/admin/files?key=' . rawurlencode($expense['receipt_path'])) : url('/uploads/' . $expense['receipt_path'])) ?>">Photo</a><?php else: ?>—<?php endif; ?></td>
                <td><?= e($expense['created_by_name'] ?? '—') ?></td>
                <td>
                    <details><summary>Edit</summary>
                        <form method="post" action="<?= e(url('/admin/finance/expenses/' . $expense['id'])) ?>" enctype="multipart/form-data" class="stack-small">
                            <?= csrf_field() ?>
                            <div class="field"><label>Date <input type="date" name="expense_date" value="<?= e($expense['expense_date']) ?>" required></label></div>
                            <div class="field"><label>Amount (Rs) <input type="text" name="amount" inputmode="decimal" value="<?= e(\App\Core\Money::toInput((int) $expense['amount_paisa'])) ?>" required></label></div>
                            <div class="field"><label>Category
                                <select name="category_id" required>
                                <?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= selected((int) $expense['category_id'] === (int) $category['id']) ?>><?= e($category['name']) ?><?= (int) $category['is_active'] ? '' : ' (deactivated)' ?></option><?php endforeach; ?>
                                </select></label></div>
                            <div class="field"><label>Payee <input type="text" name="payee" value="<?= e($expense['payee'] ?? '') ?>" maxlength="120"></label></div>
                            <div class="field"><label>Description <input type="text" name="description" value="<?= e($expense['description'] ?? '') ?>" maxlength="300"></label></div>
                            <div class="field"><label>Receipt photo <input type="file" name="receipt" accept="image/jpeg,image/png,image/webp"></label></div>
                            <button class="btn btn--primary btn--small">Save expense</button>
                        </form>
                    </details>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/finance/expenses/' . $expense['id'] . '/delete')) ?>" data-confirm="Delete this expense? Locked days refuse."><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>

    <h3>Record an expense</h3>
    <form method="post" action="<?= e(url('/admin/finance/expenses')) ?>" enctype="multipart/form-data" class="form-grid grid-2">
        <?= csrf_field() ?>
        <div class="field"><label for="new-exp-date">Date *</label><input type="date" id="new-exp-date" name="expense_date" value="<?= e($today) ?>" required></div>
        <div class="field"><label for="new-exp-amount">Amount (Rs) *</label><input type="text" id="new-exp-amount" name="amount" inputmode="decimal" required placeholder="e.g. 1500"></div>
        <div class="field"><label for="new-exp-category">Category *</label>
            <select id="new-exp-category" name="category_id" required>
            <?php foreach ($activeCategories as $category): ?><option value="<?= (int) $category['id'] ?>"><?= e($category['name']) ?></option><?php endforeach; ?>
            </select></div>
        <div class="field"><label for="new-exp-payee">Payee</label><input type="text" id="new-exp-payee" name="payee" maxlength="120"></div>
        <div class="field"><label for="new-exp-description">Description</label><input type="text" id="new-exp-description" name="description" maxlength="300"></div>
        <div class="field"><label for="new-exp-receipt">Receipt photo (JPG, PNG or WebP, up to 5 MB)</label><input type="file" id="new-exp-receipt" name="receipt" accept="image/jpeg,image/png,image/webp"></div>
        <div><button class="btn btn--primary">Record expense</button></div>
    </form>
    <p class="muted">Expenses on a locked reconciliation day cannot be added, edited or deleted — record a correction dated today instead.</p>
</section>

<section class="card stack" id="expense-categories">
    <h2>Expense categories</h2>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Category</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($categories as $category): ?>
            <tr>
                <td><strong><?= e($category['name']) ?></strong></td>
                <td><?= (int) $category['is_active'] ? '<span class="badge badge--olive">Active</span>' : '<span class="badge badge--terracotta">Deactivated</span>' ?></td>
                <td>
                    <form class="inline-form" method="post" action="<?= e(url('/admin/finance/expense-categories/' . $category['id'])) ?>"><?= csrf_field() ?><input type="text" name="name" value="<?= e($category['name']) ?>" style="width:150px" required maxlength="60" aria-label="Category name"> <button class="btn btn--ghost btn--small">Rename</button></form> ·
                    <form class="inline-form" method="post" action="<?= e(url('/admin/finance/expense-categories/' . $category['id'] . '/active')) ?>"><?= csrf_field() ?><input type="hidden" name="is_active" value="<?= (int) $category['is_active'] ? '0' : '1' ?>"><button class="linklike"><?= (int) $category['is_active'] ? 'Deactivate' : 'Restore' ?></button></form> ·
                    <form class="inline-form" method="post" action="<?= e(url('/admin/finance/expense-categories/' . $category['id'] . '/delete')) ?>" data-confirm="Delete this category? Only possible when no expense uses it."><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <form method="post" action="<?= e(url('/admin/finance/expense-categories')) ?>" class="form-grid grid-2">
        <?= csrf_field() ?>
        <div class="field"><label for="cat-name">Add category</label><input type="text" id="cat-name" name="name" required maxlength="60" placeholder="e.g. Cleaning"></div>
        <div><button class="btn btn--secondary">Add category</button></div>
    </form>
</section>

<div class="admin-panels with-side">
    <section class="card stack">
        <h2>Recent shifts</h2>
        <?php if ($shifts === []): ?><p class="muted">No shifts yet.</p><?php endif; ?>
        <?php foreach (array_slice($shifts, 0, 8) as $shift): ?>
            <div class="row-between">
                <span><a href="<?= e(url('/admin/finance/shifts/' . $shift['id'] . '/report')) ?>">Shift #<?= e($shift['id']) ?></a>
                · <?= e($shift['taker_name']) ?> <?= status_badge($shift['status']) ?><?= !empty($shift['flagged']) ? ' <span class="badge badge--amber">Difference flagged</span>' : '' ?></span>
                <span class="muted"><?= e(\App\Core\Clock::format($shift['opened_at'])) ?></span>
            </div>
        <?php endforeach; ?>
        <p><a href="<?= e(url('/admin/finance/shifts')) ?>">All shifts, force-close and reports</a></p>
    </section>
    <section class="card stack">
        <h2>Wallets</h2>
        <p class="muted">Search a student to see the statement and record a correction with a reason. Past entries never change.</p>
        <form method="get" action="<?= e(url('/admin/finance/wallets')) ?>" class="search">
            <input type="search" name="q" placeholder="Name, student ID or mobile" aria-label="Search wallets">
            <button class="btn btn--secondary btn--small">Search</button>
        </form>
        <?php foreach (array_slice($wallets, 0, 8) as $wallet): ?>
            <div class="row-between">
                <a href="<?= e(url('/admin/finance/wallets/' . $wallet['id'])) ?>"><?= e($wallet['full_name']) ?></a>
                <span><?= e(money($wallet['balance_paisa'])) ?> · <?= e($wallet['loyalty_points']) ?> pts</span>
            </div>
        <?php endforeach; ?>
    </section>
</div>
