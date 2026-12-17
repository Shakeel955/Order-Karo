<?php
/** Cart: quantities, combo lines, problems, also-added suggestions. */
$cart = $cart ?? ['lines' => [], 'total_paisa' => 0, 'item_count' => 0];
$problems = $problems ?? [];
$suggestions = $suggestions ?? [];
$favouriteIds = $favouriteIds ?? [];
$addingTo = $addingTo ?? null;
$addingUnpaid = $addingTo !== null && \App\Services\OrderChangeService::canEdit($addingTo);
?>
<?php if ($cart['lines'] === []): ?>
    <div class="empty"><?= icon('box') ?><p><?= e(__('Your cart is empty.')) ?></p>
    <a class="btn btn--primary" href="<?= e(url('/menu')) ?>"><?= e(__('Browse the menu')) ?></a></div>
<?php else: ?>
    <?php if ($problems !== []): ?>
        <section class="card stack-small" role="alert">
            <h2><?= e(__('Before you order')) ?></h2>
            <?php foreach ($problems as $problem): ?>
                <p><?= icon('alert-circle') ?> <?= e($problem['message']) ?></p>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>
    <div class="stack">
        <?php foreach ($cart['lines'] as $line): ?>
            <section class="card stack-small">
                <div class="row-between">
                    <strong><?= e($line['name']) ?><?php if (!empty($line['combo_id'])): ?> <span class="badge badge--group"><?= e(__('Combo')) ?></span><?php endif; ?></strong>
                    <strong><?= e(money($line['line_total_paisa'])) ?></strong>
                </div>
                <?php foreach ($line['options'] as $option): ?>
                    <p class="muted"><?= e($option['group_name']) ?>: <?= e($option['option_name']) ?><?= (int) $option['price_add_on_paisa'] > 0 ? ' (+' . e(money($option['price_add_on_paisa'])) . ')' : '' ?></p>
                <?php endforeach; ?>
                <?php foreach ($line['combo_snapshot'] ?? [] as $component): ?>
                    <p class="muted">· <?= e($component['quantity'] ?? 1) ?> × <?= e($component['name'] ?? '') ?></p>
                <?php endforeach; ?>
                <?php if (!empty($line['note'])): ?><p class="muted"><?= e(__('Note')) ?>: <?= e($line['note']) ?></p><?php endif; ?>
                <p class="muted"><?= e(money($line['unit_paisa'])) ?> <?= e(__('each')) ?></p>
                <?php if ($line['unavailable']): ?>
                    <p class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e(__('No longer available — remove it to continue')) ?></p>
                <?php elseif ($line['sold_out']): ?>
                    <p class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e(__('Sold out — remove it to continue')) ?></p>
                <?php elseif (!empty($line['stock_short'])): ?>
                    <p class="badge badge--stock-problem"><?= icon('alert-circle') ?> <?= e(__('Not enough stock right now — reduce the quantity or remove it')) ?></p>
                <?php elseif ($line['price_changed']): ?>
                    <p class="badge badge--amber"><?= icon('alert-circle') ?> <?= e(__('Price changed to')) ?> <?= e(money($line['unit_paisa'])) ?> — <?= e(__('you will confirm at checkout')) ?></p>
                <?php endif; ?>
                <div class="row-between">
                    <form method="post" action="<?= e(url('/cart/items/' . $line['id'])) ?>" class="inline-form qty-form">
                        <?= csrf_field() ?>
                        <label class="visually-hidden" for="qty-<?= e($line['id']) ?>"><?= e(__('Quantity of')) ?> <?= e($line['name']) ?></label>
                        <input id="qty-<?= e($line['id']) ?>" name="quantity" type="number" min="0" max="99" value="<?= e($line['quantity']) ?>" inputmode="numeric">
                        <button class="btn btn--secondary btn--small"><?= e(__('Update')) ?></button>
                    </form>
                    <form method="post" action="<?= e(url('/cart/items/' . $line['id'] . '/remove')) ?>" class="inline-form">
                        <?= csrf_field() ?><button class="linklike linklike--danger"><?= e(__('Remove')) ?></button>
                    </form>
                </div>
            </section>
        <?php endforeach; ?>
    </div>

    <?php if ($suggestions !== []): ?>
        <section class="card stack">
            <h2><?= e(__('Students also added')) ?></h2>
            <div class="menu-grid">
                <?php foreach ($suggestions as $item): ?>
                    <article class="menu-card">
                        <div class="menu-card-body">
                            <h3><?= e(\App\Services\MenuService::displayName($item)) ?></h3>
                            <p class="muted"><?= e(money($item['price_paisa'])) ?></p>
                            <div class="row-between">
                                <?php if (($item['option_groups'] ?? []) === []): ?>
                                    <form method="post" action="<?= e(url('/cart/items')) ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="menu_item_id" value="<?= e($item['id']) ?>">
                                        <input type="hidden" name="quantity" value="1">
                                        <button class="btn btn--primary btn--small"><?= e(__('Add')) ?></button>
                                    </form>
                                <?php else: ?>
                                    <a class="btn btn--primary btn--small" href="<?= e(url('/menu/items/' . $item['id'])) ?>"><?= e(__('Add')) ?></a>
                                <?php endif; ?>
                                <?= partial('partials/favourite-button', [
                                    'itemId' => $item['id'],
                                    'isFavourite' => in_array((int) $item['id'], $favouriteIds, true),
                                ]) ?>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <section class="card stack">
        <div class="row-between"><span><?= e(__('Subtotal')) ?></span><strong><?= e(money($cart['total_paisa'])) ?></strong></div>
        <p class="muted"><?= e(__('Discounts, promo codes, loyalty points and tax are worked out at checkout.')) ?></p>
        <?php if ($addingTo !== null): ?>
            <p class="banner banner--info" role="status"><?= icon('receipt') ?> <?= e(__('Adding to order')) ?> <strong><?= e($addingTo['number']) ?></strong>.
                <?= $addingUnpaid ? e(__('These items join that order and its total goes up. Nothing else changes.')) : e(__('You pay for these items now. They are placed as a linked order and shown on the same bill.')) ?></p>
            <form method="post" action="<?= e(url('/orders/' . $addingTo['public_id'] . '/add-cart')) ?>">
                <?= csrf_field() ?>
                <button class="btn btn--primary btn--block"><?= e(__('Add to order')) ?> <?= e($addingTo['number']) ?></button>
            </form>
            <form method="post" action="<?= e(url('/orders/' . $addingTo['public_id'] . '/add-stop')) ?>">
                <?= csrf_field() ?>
                <button class="btn btn--secondary btn--block"><?= e(__('Place a separate order instead')) ?></button>
            </form>
        <?php else: ?>
        <a class="btn btn--primary btn--block" href="<?= e(url('/checkout')) ?>"><?= e(__('Check out')) ?></a>
        <?php endif; ?>
        <div class="row-between">
            <a href="<?= e(url('/menu')) ?>"><?= e(__('Add more items')) ?></a>
            <form method="post" action="<?= e(url('/cart/empty')) ?>" class="inline-form" data-confirm="<?= e(__('Empty your cart?')) ?>">
                <?= csrf_field() ?><button class="linklike linklike--danger"><?= e(__('Empty cart')) ?></button>
            </form>
        </div>
    </section>
<?php endif; ?>
