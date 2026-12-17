<?php
/** Kitchen board: Confirmed + Preparing, oldest first. Awaiting payment never shows. */
$board = $board ?? [];
$messages = $messages ?? [];
$handover = $handover ?? [];
$callAlerts = $callAlerts ?? [];
$menuItems = $menuItems ?? [];
$isAdmin = $isAdmin ?? false;
$confirmed = array_filter($board, fn ($e) => $e['order']['status'] === 'confirmed');
$preparing = array_filter($board, fn ($e) => $e['order']['status'] === 'preparing');
$soldOutCount = count(array_filter($menuItems, fn ($i) => (int) $i['manual_sold_out'] || (int) $i['auto_sold_out']));
$card = function (array $entry) use ($isAdmin): void {
    $order = $entry['order'];
    ?>
    <article class="kds-card">
        <div class="kds-band kds-band--<?= e($entry['band']['band']) ?>">
            <?= icon($entry['band']['band'] === 'red' ? 'alert-circle' : 'clock') ?> <?= e($entry['band']['label']) ?>
        </div>
        <div class="kds-head">
            <span class="kds-number"><?= e($order['number']) ?></span>
            <span class="kds-table"><?= $order['table_number'] ? 'Table ' . e($order['table_number']) : 'Counter' ?> · <?= e($order['customer_name'] ?? 'Walk-in') ?></span>
            <?= status_badge($order['status']) ?>
        </div>
        <p><?= partial('partials/order-badges', ['order' => $order]) ?> <a class="btn btn--ghost btn--small" href="<?= e(url('/kitchen/orders/' . $order['id'] . '/ticket')) ?>">Print ticket</a></p>
        <?php if (!empty($entry['call_alert'])): ?>
            <div class="allergen-banner" role="alert"><?= icon('bell') ?> Call: <?= e($entry['call_alert']['reason']) ?>
                <form method="post" action="<?= e(url('/api/kitchen/orders/' . $order['id'] . '/call/acknowledge')) ?>" class="inline-form">
                    <?= csrf_field() ?><button class="btn btn--secondary btn--small">Acknowledge</button>
                </form>
            </div>
        <?php endif; ?>
        <?php if (!empty($order['customer_note'])): ?>
            <?php $noteAllergen = (bool) preg_match('/allerg|nut|peanut|dairy|milk|gluten|egg|soy|shellfish|seafood|sesame|mustard/i', (string) $order['customer_note']); ?>
            <p class="allergen-banner<?= $noteAllergen ? ' allergen-banner--strong' : '' ?>"><?= icon('alert-circle') ?> <?= $noteAllergen ? 'ALLERGY: ' : 'Customer note: ' ?><?= e($order['customer_note']) ?></p>
        <?php endif; ?>
        <ul class="kds-items">
            <?php foreach ($entry['items'] as $item): ?>
                <li>
                    <div class="row-between">
                        <span class="kds-name"><?= e($item['quantity']) ?> × <?= e($item['name']) ?></span>
                        <span class="source-tag"><?= $item['fulfilment_source'] === 'inventory' ? 'Inventory' : 'Kitchen' ?></span>
                    </div>
                    <?php foreach ($item['options'] as $option): ?>
                        <p class="muted"><?= e($option['group_name']) ?>: <?= e($option['option_name']) ?></p>
                    <?php endforeach; ?>
                    <?php if (!empty($item['combo_snapshot'])): ?>
                        <p class="kds-combo">
                            <?php foreach ($item['combo_snapshot']['components'] ?? [] as $component): ?>
                                <?= e($component['quantity']) ?> × <?= e($component['item_name'] ?? $component['name'] ?? '') ?><br>
                            <?php endforeach; ?>
                        </p>
                    <?php endif; ?>
                    <?php if (!empty($item['note'])): ?>
                        <?php $allergen = (bool) preg_match('/allerg|nut|peanut|dairy|milk|gluten|egg|soy|shellfish|seafood|sesame|mustard/i', (string) $item['note']); ?>
                        <p class="<?= $allergen ? 'allergen-banner allergen-banner--strong' : 'muted' ?>"><?= $allergen ? icon('alert-circle') . ' ALLERGY: ' : 'Note: ' ?><?= e($item['note']) ?></p>
                    <?php endif; ?>
                    <div class="row-between">
                        <?= status_badge($item['status']) ?>
                        <?php if ($item['status'] === 'pending'): ?>
                            <form method="post" action="<?= e(url('/api/kitchen/items/' . $item['id'] . '/status')) ?>" class="inline-form">
                                <?= csrf_field() ?><input type="hidden" name="status" value="preparing">
                                <button class="btn btn--primary btn--small">Start</button>
                            </form>
                        <?php elseif ($item['status'] === 'preparing'): ?>
                            <form method="post" action="<?= e(url('/api/kitchen/items/' . $item['id'] . '/status')) ?>" class="inline-form">
                                <?= csrf_field() ?><input type="hidden" name="status" value="ready">
                                <button class="btn btn--primary btn--small">Mark ready</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php foreach ($entry['notes'] ?? [] as $note): ?>
            <p class="muted"><?= icon('chat') ?> <?= e($note['author_name']) ?>: <?= e($note['note']) ?></p>
        <?php endforeach; ?>
    </article>
    <?php
};
?>
<div data-live-reload data-interval="10000" data-sound-alerts="<?= $callAlerts !== [] ? '1' : '0' ?>">
    <?php if (!$isAdmin): ?>
        <?= partial('partials/staff-banners', ['messages' => $messages, 'handover' => $handover, 'acknowledgePath' => '/kitchen/acknowledge']) ?>
    <?php else: ?>
        <h1>Kitchen board</h1>
        <p class="muted">Admin view — actions here are audited as Admin.</p>
    <?php endif; ?>

    <?php foreach ($callAlerts as $alert): ?>
        <div class="banner banner--call" role="alert"><?= icon('bell') ?>
            <span><strong>Call for order <?= e($alert['number']) ?></strong><?= $alert['table_number'] ? ' · Table ' . e($alert['table_number']) : '' ?>: <?= e($alert['reason']) ?></span>
            <form method="post" action="<?= e(url('/api/kitchen/orders/' . $alert['order_id'] . '/call/acknowledge')) ?>" class="inline-form">
                <?= csrf_field() ?><button class="btn btn--secondary btn--small">Acknowledge</button>
            </form>
        </div>
    <?php endforeach; ?>

    <div class="row-between">
        <p class="muted"><?= count($board) ?> order<?= count($board) === 1 ? '' : 's' ?> in the kitchen · <?= $soldOutCount ?> item<?= $soldOutCount === 1 ? '' : 's' ?> sold out</p>
        <span>
            <a class="btn btn--secondary btn--small" href="<?= e(url('/kitchen/stock')) ?>">Stock</a>
            <a class="btn btn--secondary btn--small" href="<?= e(url('/kitchen/wastage')) ?>">Wastage</a>
        </span>
    </div>

    <div class="board-columns">
        <section class="board-column">
            <h2>Confirmed <span class="count-bubble"><?= count($confirmed) ?></span></h2>
            <?php if ($confirmed === []): ?><div class="empty"><p>No confirmed orders waiting.</p></div><?php endif; ?>
            <?php foreach ($confirmed as $entry) $card($entry); ?>
        </section>
        <section class="board-column">
            <h2>Preparing <span class="count-bubble"><?= count($preparing) ?></span></h2>
            <?php if ($preparing === []): ?><div class="empty"><p>Nothing being prepared.</p></div><?php endif; ?>
            <?php foreach ($preparing as $entry) $card($entry); ?>
        </section>
    </div>

    <?php if (!$isAdmin): ?>
        <section class="card stack">
            <h2>Sold out</h2>
            <p class="muted">One tap switches an item off everywhere. Confirmed orders are not affected.
                Items sold out automatically are out of stock ingredients — restock to bring them back.</p>
            <div class="quick-add">
                <?php foreach ($menuItems as $item): ?>
                    <?php
                    $manual = (int) $item['manual_sold_out'];
                    $auto = (int) $item['auto_sold_out'];
                    $soldOut = $manual || $auto;
                    if ($manual && $auto) { $label = 'Sold out manually + automatically (stock) — tap clears manual only'; }
                    elseif ($manual) { $label = 'Sold out manually — tap to bring back'; }
                    elseif ($auto) { $label = 'Sold out automatically (stock) — restock ingredients'; }
                    else { $label = 'Available — tap to mark sold out'; }
                    ?>
                    <?php if ($auto && !$manual): ?>
                        <button type="button" class="quick-add-btn is-sold-out" disabled
                                title="Restock the ingredients to bring this back">
                            <strong><?= e($item['name']) ?></strong>
                            <span><?= e($label) ?></span>
                        </button>
                    <?php else: ?>
                        <form method="post" action="<?= e(url('/kitchen/sold-out')) ?>" class="inline-form">
                            <?= csrf_field() ?><input type="hidden" name="menu_item_id" value="<?= e($item['id']) ?>">
                            <button class="quick-add-btn<?= $soldOut ? ' is-sold-out' : '' ?>">
                                <strong><?= e($item['name']) ?></strong>
                                <span><?= e($label) ?></span>
                            </button>
                        </form>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
            <div class="divider"></div>
            <h2>Report an item you cannot make</h2>
            <form method="post" action="<?= e(url('/kitchen/reports')) ?>" class="stack-small">
                <?= csrf_field() ?>
                <div class="field"><label for="report-item">Item</label>
                    <select id="report-item" name="menu_item_id" required>
                        <option value="">Choose the item</option>
                        <?php foreach ($menuItems as $item): ?>
                            <option value="<?= e($item['id']) ?>"><?= e($item['name']) ?> · <?= e($item['category_name']) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="field"><label for="report-reason">Reason</label>
                    <input id="report-reason" name="reason" maxlength="100" required placeholder="Oven down, out of paneer…"></div>
                <button class="btn btn--secondary">Report to counter and Admin</button>
            </form>
        </section>
        <?= partial('partials/staff-comms', ['messagePath' => '/kitchen/messages', 'handoverPath' => '/kitchen/handover', 'otherScreen' => 'counter', 'ownAudience' => 'kitchen']) ?>
    <?php endif; ?>
</div>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
    // Call alert sound: once per set of calls, respecting the global mute
    // in the staff layout (localStorage ok-sound-muted).
    if (!document.querySelector('[data-sound-alerts="1"]')) return;
    var signature = Array.from(document.querySelectorAll('.banner--call'))
        .map(function (el) { return el.textContent.trim(); }).join('|');
    if (sessionStorage.getItem('ok-kitchen-call-seen') === signature) return;
    sessionStorage.setItem('ok-kitchen-call-seen', signature);
    if (window.OK && OK.sound) OK.sound.beep('call');
})();
</script>
