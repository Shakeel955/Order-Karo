<?php
/** One wallet: statement, loyalty history and reasoned corrections (P3-WAL-07/08). */
$user = $user ?? [];
$balance = $balance ?? 0;
$statement = $statement ?? [];
$loyaltyBalance = $loyaltyBalance ?? 0;
$loyaltyHistory = $loyaltyHistory ?? [];
?>
<div class="page-head">
    <div><h1>Wallet — <?= e($user['full_name'] ?? '') ?></h1>
    <p class="muted"><?= e($user['student_id'] ?? '') ?><?= !empty($user['class_name']) ? ' · ' . e($user['class_name']) : '' ?>
    · Balance <strong><?= e(money($balance)) ?></strong> · Loyalty <strong><?= e($loyaltyBalance) ?> points</strong></p></div>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/users/' . ($user['id'] ?? 0))) ?>">User record</a>
        <a class="btn btn--ghost" href="<?= e(url('/admin/finance/wallets')) ?>">All wallets</a>
    </div>
</div>

<div class="admin-panels with-side">
    <div class="stack">
        <section class="card stack">
            <h2>Wallet statement</h2>
            <?php if ($statement === []): ?><p class="muted">No wallet entries yet.</p>
            <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>When</th><th>Type</th><th class="num">Amount</th><th class="num">Balance after</th><th>Reason / order</th><th>By</th></tr></thead>
                <tbody>
                <?php foreach ($statement as $entry): ?>
                    <tr>
                        <td><?= e(\App\Core\Clock::format($entry['created_at'])) ?></td>
                        <td><?= e(ucfirst(str_replace('_', ' ', (string) $entry['type']))) ?></td>
                        <td class="num"><?= e(money($entry['amount_paisa'])) ?></td>
                        <td class="num"><?= e(money($entry['balance_after_paisa'])) ?></td>
                        <td><?= e($entry['reason'] ?? '') ?><?= !empty($entry['order_number']) ? ' · Order ' . e($entry['order_number']) : '' ?></td>
                        <td><?= e($entry['actor_name'] ?? 'System') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </section>

        <section class="card stack">
            <h2>Loyalty history</h2>
            <?php if ($loyaltyHistory === []): ?><p class="muted">No loyalty entries yet.</p>
            <?php else: ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th>When</th><th>Type</th><th class="num">Points</th><th class="num">Balance after</th><th>Reason</th></tr></thead>
                <tbody>
                <?php foreach ($loyaltyHistory as $entry): ?>
                    <tr>
                        <td><?= e(\App\Core\Clock::format($entry['created_at'])) ?></td>
                        <td><?= e(ucfirst(str_replace('_', ' ', (string) $entry['type']))) ?></td>
                        <td class="num"><?= (int) $entry['points'] > 0 ? '+' : '' ?><?= e($entry['points']) ?></td>
                        <td class="num"><?= e($entry['balance_after'] ?? '') ?></td>
                        <td><?= e($entry['reason'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </section>
    </div>

    <aside class="stack">
        <section class="card side-panel stack">
            <h2>Correct wallet</h2>
            <p class="muted">Adds a correction entry with your name and reason. Past entries never change, and the balance cannot go below zero.</p>
            <form method="post" action="<?= e(url('/admin/finance/wallets/' . $user['id'] . '/correct')) ?>" class="stack-small">
                <?= csrf_field() ?>
                <div class="field"><label for="wc-amount">Amount (Rs, + add / − remove)</label>
                    <input type="text" id="wc-amount" name="amount" inputmode="decimal" required placeholder="e.g. 50 or -50"></div>
                <div class="field"><label for="wc-reason">Reason *</label>
                    <input type="text" id="wc-reason" name="reason" required maxlength="200"></div>
                <button class="btn btn--primary btn--block">Record wallet correction</button>
            </form>
        </section>
        <section class="card side-panel stack">
            <h2>Correct loyalty points</h2>
            <form method="post" action="<?= e(url('/admin/finance/wallets/' . $user['id'] . '/loyalty-correct')) ?>" class="stack-small">
                <?= csrf_field() ?>
                <div class="field"><label for="lc-points">Points (+ add / − remove)</label>
                    <input type="number" id="lc-points" name="points" step="1" required placeholder="e.g. 20 or -20"></div>
                <div class="field"><label for="lc-reason">Reason *</label>
                    <input type="text" id="lc-reason" name="reason" required maxlength="200"></div>
                <button class="btn btn--primary btn--block">Record loyalty correction</button>
            </form>
        </section>
    </aside>
</div>
