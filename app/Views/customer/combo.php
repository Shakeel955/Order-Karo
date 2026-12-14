<?php
/** Combo detail: fixed items, category choices, quantity, add to cart. */
$combo = $combo ?? [];
$cartCount = (int) ($cartCount ?? 0);
$description = \App\Services\MenuService::displayDescription($combo);
?>
<p><a href="<?= e(url('/menu')) ?>">← <?= e(__('Back to menu')) ?></a></p>
<section class="card stack">
    <div class="row-between">
        <h2><?= e(\App\Services\MenuService::displayName($combo)) ?></h2>
        <strong><?= e(money($combo['price_paisa'])) ?></strong>
    </div>
    <?php if ($description !== ''): ?><p><?= e($description) ?></p><?php endif; ?>
    <span class="badge badge--group"><?= icon('box') ?> <?= e(__('Combo')) ?></span>

    <form method="post" action="<?= e(url('/cart/combos')) ?>" class="stack">
        <?= csrf_field() ?>
        <input type="hidden" name="combo_id" value="<?= e($combo['id']) ?>">
        <?php foreach ($combo['components'] ?? [] as $component): ?>
            <?php if (!empty($component['menu_item_id'])): ?>
                <?php $fixed = $component['fixed_item'] ?? null; ?>
                <div class="row-between">
                    <span><?= e($component['quantity']) ?> × <?= e($fixed !== null ? \App\Services\MenuService::displayName($fixed) : $component['item_name']) ?></span>
                    <?php if ($fixed === null || !empty($fixed['sold_out'])): ?>
                        <span class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e(__('Sold out')) ?></span>
                    <?php else: ?>
                        <span class="muted"><?= e(__('Included')) ?></span>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php $needed = max(1, (int) $component['choice_count']); ?>
                <fieldset class="option-group">
                    <legend><?= e(__('Choose')) ?> <?= e($needed) ?> · <?= e($component['category_name']) ?></legend>
                    <?php if (($component['choice_items'] ?? []) === []): ?>
                        <p class="muted"><?= e(__('No items available in this category right now.')) ?></p>
                    <?php endif; ?>
                    <?php foreach ($component['choice_items'] ?? [] as $choice): ?>
                        <label class="option-row<?= !empty($choice['sold_out']) ? ' is-disabled' : '' ?>">
                            <input type="<?= $needed === 1 ? 'radio' : 'checkbox' ?>"
                                   name="choices[<?= e($component['category_id']) ?>][]"
                                   value="<?= e($choice['id']) ?>"
                                   <?= $needed === 1 ? 'required' : '' ?>
                                   <?= !empty($choice['sold_out']) ? 'disabled' : '' ?>>
                            <span><?= e(\App\Services\MenuService::displayName($choice)) ?></span>
                            <span class="muted"><?= !empty($choice['sold_out']) ? e(__('Sold out')) : e(money($choice['price_paisa'])) ?></span>
                        </label>
                    <?php endforeach; ?>
                    <?php if ($needed > 1): ?>
                        <p class="field-hint"><?= e(__('Tick exactly')) ?> <?= e($needed) ?> <?= e(__('items.')) ?></p>
                    <?php endif; ?>
                </fieldset>
            <?php endif; ?>
        <?php endforeach; ?>
        <div class="field">
            <label for="combo-qty"><?= e(__('Quantity')) ?></label>
            <input id="combo-qty" name="quantity" type="number" min="1" max="99" value="1" inputmode="numeric">
        </div>
        <div class="field">
            <label for="combo-note"><?= e(__('Note for the kitchen')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
            <input id="combo-note" name="note" maxlength="200">
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Add combo to cart')) ?> · <?= e(money($combo['price_paisa'])) ?></button>
    </form>
</section>
<?php if ($cartCount > 0): ?>
    <a class="cart-bar" href="<?= e(url('/cart')) ?>"><?= icon('box') ?> <?= e(__('View cart')) ?> · <?= e($cartCount) ?></a>
<?php endif; ?>
