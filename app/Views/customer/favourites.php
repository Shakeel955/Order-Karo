<?php
/** Favourite items with add and remove actions. */
$items = $items ?? [];
?>
<?php if ($items === []): ?>
    <div class="empty"><?= icon('cup') ?><p><?= e(__('No favourites yet. Tap Favourite on a menu item to save it here.')) ?></p>
    <a class="btn btn--primary" href="<?= e(url('/menu')) ?>"><?= e(__('Browse the menu')) ?></a></div>
<?php else: ?>
    <div class="menu-grid">
        <?php foreach ($items as $item): ?>
            <article class="menu-card<?= !empty($item['sold_out']) ? ' is-sold-out' : '' ?>">
                <?php if (image_url($item['thumb_path'] ?? $item['image_path'] ?? null) !== null): ?>
                    <img class="menu-thumb" src="<?= e(image_url($item['thumb_path'] ?? $item['image_path'])) ?>" alt="">
                <?php else: ?>
                    <span class="menu-thumb menu-thumb--icon"><?= icon('cup') ?></span>
                <?php endif; ?>
                <div class="menu-card-body">
                    <h3><?= e(\App\Services\MenuService::displayName($item)) ?></h3>
                    <?php $description = \App\Services\MenuService::displayDescription($item); ?>
                    <?php if ($description !== ''): ?><p class="muted"><?= e($description) ?></p><?php endif; ?>
                    <div class="row-between">
                        <strong><?= e(money($item['price_paisa'])) ?></strong>
                        <?php if (!empty($item['sold_out'])): ?>
                            <span class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e(__('Sold out')) ?></span>
                        <?php else: ?>
                            <a class="btn btn--primary btn--small" href="<?= e(url('/menu/items/' . $item['id'])) ?>"><?= e(__('Add')) ?></a>
                        <?php endif; ?>
                    </div>
                    <?= partial('partials/favourite-button', ['itemId' => $item['id'], 'isFavourite' => true]) ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
