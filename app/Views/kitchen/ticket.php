<?php
/** Kitchen ticket, thermal-style (80mm). Items, options, notes and allergy warning; no prices. */
$order = $order ?? [];
$items = $items ?? [];
$back = $back ?? '/kitchen';
$note = (string) ($order['customer_note'] ?? '');
$allergen = $note !== '' && preg_match('/allerg|nut|peanut|dairy|milk|gluten|egg|soy|shellfish|seafood|sesame|mustard/i', $note);
?>
<main class="gateway-page receipt-page">
    <div class="no-print row-between">
        <a class="btn btn--secondary" href="<?= e(url($back)) ?>">← Kitchen board</a>
        <button type="button" class="btn btn--primary" data-print>Print ticket</button>
    </div>
    <article class="receipt-print receipt-print--80mm kitchen-ticket">
        <h1 class="kitchen-ticket__number"><?= e($order['number']) ?></h1>
        <p><strong><?= $order['table_number'] ? 'TABLE ' . e($order['table_number']) : 'COUNTER' ?></strong>
            · <?= e($order['customer_name'] ?? 'Walk-in') ?></p>
        <p><?= e(substr((string) ($order['confirmed_at'] ?? $order['placed_at']), 11, 5)) ?> UTC<?= !empty($order['is_rush']) ? ' · RUSH' : '' ?></p>
        <hr>
        <ul class="kitchen-ticket__items">
            <?php foreach ($items as $item): ?>
                <li>
                    <strong><?= e($item['quantity']) ?> × <?= e($item['name']) ?></strong>
                    <?php foreach ($item['options'] as $o): ?><div>+ <?= e($o['group_name']) ?>: <?= e($o['option_name']) ?></div><?php endforeach; ?>
                    <?php if (!empty($item['note'])): ?><div>Note: <?= e($item['note']) ?></div><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($note !== ''): ?><hr><p><strong><?= $allergen ? 'ALLERGY: ' : 'Customer note: ' ?></strong><?= e($note) ?></p><?php endif; ?>
    </article>
</main>
