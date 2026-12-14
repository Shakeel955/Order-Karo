<?php
/** Shift open/close, PIN set/change, cash wallet top-up. */
$shift = $shift ?? null;
$totals = $totals ?? null;
$recentShifts = $recentShifts ?? [];
$hasPin = !empty($hasPin);
$pinLocked = !empty($pinLocked);
$pinWindowValid = !empty($pinWindowValid);
$cashToday = $cashToday ?? ['count' => 0, 'total_paisa' => 0];
?>
<?php if ($shift === null): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span><strong>No open shift.</strong> Cash acceptance, cash wallet top-ups and cash refunds need an open shift. Open your shift below first.</span></p>
<?php else: ?>
    <p class="banner banner--success" role="status"><?= icon('check-circle') ?>
        <span>Shift #<?= e($shift['id']) ?> is open since <?= e(\App\Core\Clock::format($shift['opened_at'])) ?>.
        Expected cash: <strong><?= e(money($totals['expected_cash_paisa'])) ?></strong>.</span></p>
<?php endif; ?>
<?php if (!$hasPin): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span><strong>Set your PIN.</strong> Cash, refunds, overrides and cash top-ups need your PIN.</span></p>
<?php elseif ($pinLocked): ?>
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> <span>PIN entry is locked after too many wrong PINs. Ask Admin if you need help.</span></p>
<?php endif; ?>

<div class="counter-builder">
    <section class="stack">
        <?php if ($shift === null): ?>
            <section class="card stack">
                <h2>Open shift</h2>
                <form method="post" action="<?= e(url('/counter/shift/open')) ?>" class="stack">
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="opening_float">Opening float (Rs)</label>
                        <input id="opening_float" name="opening_float" inputmode="decimal" required placeholder="1000">
                        <p class="field-hint">Cash in the till at the start of your shift.</p>
                    </div>
                    <button class="btn btn--primary btn--block">Open shift</button>
                </form>
            </section>
        <?php else: ?>
            <section class="card stack">
                <h2>Shift #<?= e($shift['id']) ?> totals</h2>
                <?= partial('partials/shift-totals', ['shift' => $shift, 'totals' => $totals]) ?>
                <a class="btn btn--secondary" href="<?= e(url('/counter/shift/report')) ?>">Printable shift report</a>
            </section>
            <section class="card stack">
                <h2>Close shift</h2>
                <form method="post" action="<?= e(url('/counter/shift/close')) ?>" class="stack"
                      onsubmit="return OK.confirmDialog('Close your shift with the counted cash?')">
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="counted_cash">Counted cash (Rs)</label>
                        <input id="counted_cash" name="counted_cash" inputmode="decimal" required placeholder="<?= e(money($totals['expected_cash_paisa'])) ?>">
                        <p class="field-hint">Expected: <?= e(money($totals['expected_cash_paisa'])) ?>. A large difference needs a note.</p>
                    </div>
                    <div class="field">
                        <label for="close-note">Note <span class="muted">(needed if the difference is large)</span></label>
                        <input id="close-note" name="note" maxlength="300">
                    </div>
                    <button class="btn btn--danger btn--block">Close shift</button>
                </form>
            </section>
        <?php endif; ?>

        <section class="card stack">
            <h2><?= $hasPin ? 'Change PIN' : 'Set PIN' ?></h2>
            <p class="muted">4 to 6 digits. Needed every time for refunds, overrides and cash top-ups, and once per window for cash acceptance<?= $pinWindowValid ? ' — your PIN window is currently valid' : '' ?>.</p>
            <form method="post" action="<?= e(url('/counter/pin')) ?>" class="stack">
                <?= csrf_field() ?>
                <?php if ($hasPin): ?>
                    <div class="field">
                        <label for="current_pin">Current PIN</label>
                        <input id="current_pin" name="current_pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="off">
                    </div>
                <?php endif; ?>
                <div class="field">
                    <label for="pin">New PIN</label>
                    <input id="pin" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="new-password">
                </div>
                <div class="field">
                    <label for="pin_confirmation">Repeat new PIN</label>
                    <input id="pin_confirmation" name="pin_confirmation" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="new-password">
                </div>
                <button class="btn btn--primary btn--block"><?= $hasPin ? 'Change PIN' : 'Set PIN' ?></button>
            </form>
        </section>
    </section>

    <aside class="stack">
        <section class="card stack">
            <h2>Cash wallet top-up</h2>
            <?php if ($shift === null): ?>
                <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> Open your shift first — cash top-ups count in the shift cash.</p>
            <?php endif; ?>
            <?php if (!$hasPin): ?>
                <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> Set your PIN first.</p>
            <?php endif; ?>
            <form method="post" action="<?= e(url('/counter/wallet/top-up')) ?>" class="stack">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="topup-student">Student ID</label>
                    <input id="topup-student" name="student_id" required maxlength="30" placeholder="2024-0153" autocomplete="off">
                </div>
                <div class="field">
                    <label for="topup-amount">Amount (Rs)</label>
                    <input id="topup-amount" name="amount" inputmode="decimal" required placeholder="500">
                    <p class="field-hint">Between <?= e(money(setting('wallet_topup_min_paisa'))) ?> and <?= e(money(setting('wallet_topup_max_paisa'))) ?>.</p>
                </div>
                <div class="field">
                    <label for="topup-pin">Your PIN</label>
                    <input id="topup-pin" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="off">
                </div>
                <button class="btn btn--primary btn--block" <?= $shift === null || !$hasPin ? 'disabled' : '' ?>>Top up wallet with cash</button>
            </form>
        </section>

        <section class="card stack-small">
            <h2>Your cash today</h2>
            <div class="row-between"><span><?= e($cashToday['count']) ?> payment<?= (int) $cashToday['count'] === 1 ? '' : 's' ?></span><strong><?= e(money($cashToday['total_paisa'])) ?></strong></div>
        </section>

        <?php if ($recentShifts !== []): ?>
            <section class="card stack-small">
                <h2>Recent shifts</h2>
                <?php foreach ($recentShifts as $recent): ?>
                    <div class="row-between">
                        <span>#<?= e($recent['id']) ?> · <?= e(\App\Core\Clock::format($recent['opened_at'])) ?></span>
                        <span><?= status_badge($recent['status']) ?>
                            <a href="<?= e(url('/counter/shift/report?shift_id=' . $recent['id'])) ?>">Report</a></span>
                    </div>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>
    </aside>
</div>
