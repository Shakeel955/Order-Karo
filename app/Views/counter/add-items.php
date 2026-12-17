<?php
/** Staff: add items to a confirmed order as a linked add-on order. */
$order = $order ?? [];
$catalog = $catalog ?? [];
$basePath = $basePath ?? '/counter';
$backPath = $backPath ?? '/counter';
$items = $items ?? [];
$paid = $paid ?? null;
$isAdmin = !empty($isAdmin);
?>
<section class="card stack">
    <h2>Order <?= e($order['number']) ?> · <?= e(status_label($order['status'])) ?></h2>
    <p class="muted"><?= e($order['customer_name'] ?? 'Walk-in') ?> · <?= $order['table_number'] ? 'Table ' . e($order['table_number']) : 'Counter collection' ?></p>
    <p class="banner banner--info"><?= icon('receipt') ?> The customer cannot change a confirmed order. Items you add here become a linked add-on order
        at the same table. It is paid like any other order and shown on the customer's bill. To <strong>remove</strong> an item, use <em>Refund</em> with the item ticked,
        or cancel the order.</p>
</section>
<?php if ($paid !== null && $items !== []): ?>
<form method="post" action="<?= e(url($basePath . '/refund')) ?>" class="card stack-small" data-confirm="Remove the ticked items and refund them?">
    <?= csrf_field() ?>
    <h3>Remove items (refund)</h3>
    <p class="muted">Tick what the customer no longer wants. They are refunded now. Tell the kitchen too, so they do not make it.</p>
    <?php if ($isAdmin): ?><input type="hidden" name="mode" value="item"><?php endif; ?>
    <?php foreach ($items as $item): ?>
        <label class="option-row"><input type="checkbox" name="item_ids[]" value="<?= (int) $item['id'] ?>">
            <span><?= e($item['quantity']) ?> × <?= e($item['name']) ?> — <?= e(money($item['line_total_paisa'])) ?></span></label>
    <?php endforeach; ?>
    <div class="field"><label for="rm-method">Refund to</label>
        <select id="rm-method" name="method">
            <option value="wallet" <?= empty($order['customer_user_id']) ? 'disabled' : '' ?>>Student wallet</option>
            <option value="original">Original payment method</option>
            <?php if (!$isAdmin): ?><option value="cash">Cash (open shift + PIN)</option><?php endif; ?>
        </select></div>
    <div class="field"><label for="rm-reason">Reason</label><input id="rm-reason" name="reason" required maxlength="200"></div>
    <?php if (!$isAdmin): ?>
        <div class="field"><label for="rm-pin">Your PIN</label>
            <input id="rm-pin" name="pin" type="password" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="off"></div>
    <?php endif; ?>
    <button class="btn btn--danger btn--block">Remove and refund</button>
</form>
<?php endif; ?>
<form method="post" action="<?= e(url($basePath . '/add-items')) ?>" class="stack">
    <?= csrf_field() ?>
    <?php foreach ($catalog as $category): ?>
        <section class="card stack-small">
            <h3><?= e($category['name']) ?></h3>
            <?php foreach ($category['items'] as $item): ?>
                <?php if (!empty($item['option_groups'])) { continue; } ?>
                <div class="row-between">
                    <label for="qty-<?= e($item['id']) ?>"><?= e($item['name']) ?> <span class="muted"><?= e(money($item['price_paisa'])) ?></span></label>
                    <input id="qty-<?= e($item['id']) ?>" name="qty[<?= e($item['id']) ?>]" type="number" min="0" max="20" value="0" inputmode="numeric" style="width:5rem">
                </div>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    <div class="field"><label for="note">Note <span class="muted">(optional)</span></label>
        <input id="note" name="note" maxlength="200"></div>
    <button class="btn btn--primary btn--block">Add to order <?= e($order['number']) ?></button>
    <a class="btn btn--secondary btn--block" href="<?= e(url($backPath)) ?>">Back</a>
</form>
