<?php
/** Item detail: choose options, quantity and a note, then add to cart. */
$item = $item ?? [];
$isFavourite = !empty($isFavourite);
?>
<p><a href="<?= e(url('/menu')) ?>">← <?= e(__('Back to menu')) ?></a></p>
<section class="card stack">
    <?php if (image_url($item['image_path'] ?? null) !== null): ?>
        <img class="item-photo" src="<?= e(image_url($item['image_path'])) ?>" alt="">
    <?php endif; ?>
    <div class="row-between"><h2><?= e(\App\Services\MenuService::displayName($item)) ?></h2><strong><?= e(money($item['price_paisa'])) ?></strong></div>
    <?php $description = \App\Services\MenuService::displayDescription($item); ?>
    <?php if ($description !== ''): ?><p><?= e($description) ?></p><?php endif; ?>
    <?= partial('partials/favourite-button', ['itemId' => $item['id'], 'isFavourite' => $isFavourite]) ?>
    <?php if (($item['tags'] ?? []) !== []): ?>
        <p class="tag-row"><?php foreach ($item['tags'] as $tag): ?><span class="chip chip--cream"><?= e($tag['name']) ?></span><?php endforeach; ?></p>
    <?php endif; ?>
    <p class="muted"><?= ($item['fulfilment_source'] ?? 'kitchen') === 'inventory' ? __('From the counter shelf — ready as soon as you pay.') : __('Made fresh in the kitchen.') ?></p>

    <?php if (!empty($item['sold_out'])): ?>
        <p class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e(__('Sold out right now')) ?></p>
        <a class="btn btn--secondary btn--block" href="<?= e(url('/menu')) ?>"><?= e(__('Back to menu')) ?></a>
    <?php else: ?>
        <form method="post" action="<?= e(url('/cart/items')) ?>" class="stack" id="add-to-cart">
            <?= csrf_field() ?>
            <input type="hidden" name="menu_item_id" value="<?= e($item['id']) ?>">
            <?php foreach ($item['option_groups'] ?? [] as $group): ?>
                <fieldset class="option-group">
                    <legend><?= e($group['name']) ?>
                        <?php if (!empty($group['is_required'])): ?><span class="required-chip"><?= e(__('Required')) ?></span><?php else: ?><span class="optional-chip"><?= e(__('Optional')) ?></span><?php endif; ?>
                    </legend>
                    <?php foreach ($group['options'] as $option): ?>
                        <label class="option-row">
                            <input type="<?= $group['selection'] === 'single' ? 'radio' : 'checkbox' ?>"
                                   name="option_ids[]" value="<?= e($option['id']) ?>"
                                   data-price="<?= e($option['price_add_on_paisa']) ?>"
                                   <?= !empty($group['is_required']) && $group['selection'] === 'single' ? 'required' : '' ?>>
                            <span><?= e($option['name']) ?></span>
                            <span class="muted"><?= (int) $option['price_add_on_paisa'] > 0 ? '+' . e(money($option['price_add_on_paisa'])) : __('Included') ?></span>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
            <?php endforeach; ?>
            <div class="field">
                <label for="quantity"><?= e(__('Quantity')) ?></label>
                <div class="qty-stepper">
                    <button type="button" class="btn btn--secondary btn--small" data-qty="-1" aria-label="One less">−</button>
                    <input id="quantity" name="quantity" type="number" min="1" max="99" value="1" inputmode="numeric">
                    <button type="button" class="btn btn--secondary btn--small" data-qty="1" aria-label="One more">+</button>
                </div>
            </div>
            <div class="field">
                <label for="note"><?= e(__('Note for the kitchen')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
                <input id="note" name="note" maxlength="200" placeholder="<?= e(__('Less spicy, no onion…')) ?>">
            </div>
            <button class="btn btn--primary btn--block" id="add-btn"><?= e(__('Add to cart')) ?> · <span id="add-total"><?= e(money($item['price_paisa'])) ?></span></button>
        </form>
    <?php endif; ?>
</section>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
    var base = <?= (int) ($item['price_paisa'] ?? 0) ?>;
    var qty = document.getElementById('quantity');
    if (!qty) return;
    function fmt(paisa) { return 'Rs ' + (paisa / 100).toLocaleString('en-PK', {maximumFractionDigits: paisa % 100 ? 2 : 0}); }
    function update() {
        var add = 0;
        document.querySelectorAll('#add-to-cart input[data-price]:checked').forEach(function (el) { add += parseInt(el.dataset.price, 10) || 0; });
        var n = Math.max(1, Math.min(99, parseInt(qty.value, 10) || 1));
        document.getElementById('add-total').textContent = fmt((base + add) * n);
    }
    document.querySelectorAll('#add-to-cart input').forEach(function (el) { el.addEventListener('change', update); el.addEventListener('input', update); });
    document.querySelectorAll('[data-qty]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            qty.value = Math.max(1, Math.min(99, (parseInt(qty.value, 10) || 1) + parseInt(btn.dataset.qty, 10)));
            update();
        });
    });
    update();
})();
</script>
