<?php
/** Offline counter: cached menu, queued cash orders, sync on reconnect. */
$menuItems = $menuItems ?? [];
$tables = $tables ?? [];
$shift = $shift ?? null;
$shiftId = $shiftId ?? null;
?>
<div id="offline-app"
     data-shift-id="<?= e($shiftId ?? '') ?>"
     data-menu="<?= e(json_encode($menuItems, JSON_UNESCAPED_UNICODE)) ?>">
    <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?>
        <span><strong>Offline mode.</strong> Cash orders are queued on this device with provisional
        <strong>OFF-</strong> numbers. <strong>The kitchen only sees an order after it syncs</strong> —
        tell the customer their final number after sync.</span></p>
    <p class="banner banner--info" role="status">
        <span id="offline-connection">Checking connection…</span>
        <span class="muted">Device: <span id="offline-device">…</span></span>
        <?php if ($shift === null): ?>
            <span class="badge badge--amber">No open shift — synced cash will not count in a shift. <a href="<?= e(url('/counter/shift')) ?>">Open shift</a></span>
        <?php else: ?>
            <span class="badge badge--olive">Shift #<?= e($shift['id']) ?> open</span>
        <?php endif; ?>
    </p>

    <div class="counter-builder">
        <section class="stack">
            <h2 class="section-title">Menu (cached on this device)</h2>
            <form class="search-form" id="offline-search-form">
                <label class="visually-hidden" for="offline-q">Search cached menu</label>
                <input id="offline-q" type="search" placeholder="Search items" autocomplete="off">
            </form>
            <div id="offline-menu" class="menu-grid"></div>
            <p class="muted" id="offline-menu-note"></p>

            <section class="card stack">
                <h2>Not available offline</h2>
                <div class="offline-disabled">
                    <button type="button" class="btn btn--secondary" disabled>Wallet payment</button>
                    <span class="muted">Needs the server to check the balance.</span>
                </div>
                <div class="offline-disabled">
                    <button type="button" class="btn btn--secondary" disabled>Card / JazzCash / Easypaisa</button>
                    <span class="muted">Needs the payment gateway.</span>
                </div>
                <div class="offline-disabled">
                    <button type="button" class="btn btn--secondary" disabled>Refunds</button>
                    <span class="muted">Needs PIN, shift and server records.</span>
                </div>
                <div class="offline-disabled">
                    <button type="button" class="btn btn--secondary" disabled>Override cancel</button>
                    <span class="muted">Needs PIN and server records.</span>
                </div>
                <div class="offline-disabled">
                    <button type="button" class="btn btn--secondary" disabled>Manual payment confirmation</button>
                    <span class="muted">Admin confirmation needs the server.</span>
                </div>
                <div class="offline-disabled">
                    <button type="button" class="btn btn--secondary" disabled>Combos and promo codes</button>
                    <span class="muted">Prices are checked by the server when online.</span>
                </div>
            </section>
        </section>

        <aside class="stack">
            <section class="card stack builder-cart" aria-label="Offline order">
                <h2>Offline cash order</h2>
                <div id="offline-lines"><p class="muted">Nothing added yet. Tap an item to add one.</p></div>
                <div class="row-between"><strong>Total</strong><strong id="offline-total">Rs 0</strong></div>
                <form id="offline-form" class="stack-small">
                    <div class="field"><label for="offline-customer">Customer name <span class="muted">(optional)</span></label>
                        <input id="offline-customer" name="customer_name" maxlength="100" placeholder="Walk-in"></div>
                    <div class="field"><label for="offline-student">Student ID <span class="muted">(optional)</span></label>
                        <input id="offline-student" name="student_id" maxlength="30" placeholder="2024-0153"></div>
                    <div class="field"><label for="offline-table">Table <span class="muted">(optional)</span></label>
                        <select id="offline-table" name="table_number">
                            <option value="">Counter collection</option>
                            <?php foreach ($tables as $table): ?>
                                <option value="<?= e($table['number']) ?>">Table <?= e($table['number']) ?><?= $table['area_name'] ? ' · ' . e($table['area_name']) : '' ?></option>
                            <?php endforeach; ?>
                        </select></div>
                    <div class="field"><label for="offline-note">Note <span class="muted">(optional)</span></label>
                        <input id="offline-note" name="note" maxlength="300"></div>
                    <div class="field"><label for="offline-received">Cash received (Rs)</label>
                        <input id="offline-received" name="amount_received" inputmode="decimal" required placeholder="500"></div>
                    <p class="muted" id="offline-change" role="status"></p>
                    <button class="btn btn--primary btn--block" id="offline-queue-btn">Queue cash order offline</button>
                </form>
                <p class="field-error" id="offline-error" role="alert"></p>
            </section>

            <section class="card stack" aria-label="Queued offline orders">
                <div class="row-between">
                    <h2>Queued orders</h2>
                    <span class="count-bubble" id="offline-queue-count">0</span>
                </div>
                <div id="offline-queue"></div>
                <button type="button" class="btn btn--primary btn--block" id="offline-sync-btn">Sync now</button>
                <p class="muted">Sync sends orders in the order they were taken. Final numbers replace the OFF- numbers.</p>
                <div id="offline-results" role="status"></div>
            </section>
        </aside>
    </div>
</div>
<script src="<?= e(asset('js/offline.js')) ?>"></script>
