<?php
/** Customer menu: search + category/tag filters combine; sold-out items stay visible. */
$catalog = $catalog ?? [];
$categories = $categories ?? [];
$tags = $tags ?? [];
$q = $q ?? '';
$categoryId = $categoryId ?? null;
$tagId = $tagId ?? null;
$cartCount = $cartCount ?? 0;
$combos = $combos ?? [];
$favouriteIds = $favouriteIds ?? [];
?>
<form class="search-form" method="get" action="<?= e(url('/menu')) ?>" role="search">
    <label class="visually-hidden" for="menu-q">Search the menu</label>
    <input id="menu-q" type="search" name="q" value="<?= e($q) ?>" placeholder="<?= e(__('Search chai, sandwich…')) ?>">
    <?php if ($categoryId !== null): ?><input type="hidden" name="category" value="<?= e($categoryId) ?>"><?php endif; ?>
    <?php if ($tagId !== null): ?><input type="hidden" name="tag" value="<?= e($tagId) ?>"><?php endif; ?>
    <button class="btn btn--secondary btn--small"><?= e(__('Search')) ?></button>
</form>

<nav class="filter-row" aria-label="Categories">
    <a class="filter-chip<?= $categoryId === null ? ' is-active' : '' ?>" href="<?= e(url('/menu' . ($q !== '' ? '?q=' . rawurlencode($q) : ''))) ?>"><?= e(__('All')) ?></a>
    <?php foreach ($categories as $category): ?>
        <a class="filter-chip<?= $categoryId === (int) $category['id'] ? ' is-active' : '' ?>"
           href="<?= e(url('/menu?category=' . $category['id'] . ($q !== '' ? '&q=' . rawurlencode($q) : '') . ($tagId !== null ? '&tag=' . $tagId : ''))) ?>"><?= e($category['name']) ?></a>
    <?php endforeach; ?>
</nav>
<?php if ($tags !== []): ?>
    <nav class="filter-row" aria-label="Tags">
        <?php foreach ($tags as $tag): ?>
            <a class="filter-chip<?= $tagId === (int) $tag['id'] ? ' is-active' : '' ?>"
               href="<?= e(url('/menu?tag=' . $tag['id'] . ($q !== '' ? '&q=' . rawurlencode($q) : '') . ($categoryId !== null ? '&category=' . $categoryId : ''))) ?>"><?= e($tag['name']) ?></a>
        <?php endforeach; ?>
        <?php if ($tagId !== null): ?><a class="filter-chip" href="<?= e(url('/menu')) ?>"><?= e(__('Clear filters')) ?></a><?php endif; ?>
    </nav>
<?php endif; ?>

<?php if ($catalog === []): ?>
    <div class="empty"><?= icon('search') ?><p><?= e(__('Nothing matches. Try a different search or clear the filters.')) ?></p>
    <a class="btn btn--secondary" href="<?= e(url('/menu')) ?>"><?= e(__('Show the whole menu')) ?></a></div>
<?php endif; ?>

<?php foreach ($catalog as $category): ?>
    <section>
        <h2 class="section-title"><?= e($category['name']) ?></h2>
        <div class="menu-grid">
            <?php foreach ($category['items'] as $item): ?>
                <article class="menu-card<?= $item['sold_out'] ? ' is-sold-out' : '' ?>">
                    <?php if (image_url($item['thumb_path'] ?? $item['image_path'] ?? null) !== null): ?>
                        <img class="menu-thumb" src="<?= e(image_url($item['thumb_path'] ?? $item['image_path'])) ?>" alt="">
                    <?php else: ?>
                        <span class="menu-thumb menu-thumb--icon"><?= icon('cup') ?></span>
                    <?php endif; ?>
                    <div class="menu-card-body">
                        <h3><?= e(\App\Services\MenuService::displayName($item)) ?></h3>
                        <?php $description = \App\Services\MenuService::displayDescription($item); ?>
                        <?php if ($description !== ''): ?><p class="muted"><?= e($description) ?></p><?php endif; ?>
                        <?php if ($item['tags'] !== []): ?>
                            <p class="tag-row"><?php foreach ($item['tags'] as $tag): ?><span class="chip chip--cream"><?= e($tag['name']) ?></span><?php endforeach; ?></p>
                        <?php endif; ?>
                        <div class="row-between">
                            <strong><?= e(money($item['price_paisa'])) ?></strong>
                            <?php if ($item['sold_out']): ?>
                                <span class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e(__('Sold out')) ?></span>
                            <?php else: ?>
                                <a class="btn btn--primary btn--small" href="<?= e(url('/menu/items/' . $item['id'])) ?>"><?= e(__('Add')) ?></a>
                            <?php endif; ?>
                        </div>
                        <?= partial('partials/favourite-button', [
                            'itemId' => $item['id'],
                            'isFavourite' => in_array((int) $item['id'], $favouriteIds, true),
                        ]) ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>

<?php if ($combos !== []): ?>
    <section>
        <h2 class="section-title"><?= e(__('Combos')) ?></h2>
        <div class="menu-grid">
            <?php foreach ($combos as $combo): ?>
                <article class="menu-card">
                    <span class="menu-thumb menu-thumb--icon"><?= icon('box') ?></span>
                    <div class="menu-card-body">
                        <h3><?= e(\App\Services\MenuService::displayName($combo)) ?></h3>
                        <?php $comboDescription = \App\Services\MenuService::displayDescription($combo); ?>
                        <?php if ($comboDescription !== ''): ?><p class="muted"><?= e($comboDescription) ?></p><?php endif; ?>
                        <p class="muted">
                            <?php foreach ($combo['components'] as $component): ?>
                                <?= e($component['menu_item_id'] ? $component['quantity'] . ' × ' . $component['item_name'] : __('Choose') . ' ' . max(1, (int) $component['choice_count']) . ' · ' . $component['category_name']) ?><br>
                            <?php endforeach; ?>
                        </p>
                        <div class="row-between">
                            <strong><?= e(money($combo['price_paisa'])) ?></strong>
                            <a class="btn btn--primary btn--small" href="<?= e(url('/menu/combos/' . $combo['id'])) ?>"><?= e(__('View combo')) ?></a>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($cartCount > 0): ?>
    <a class="cart-bar" href="<?= e(url('/cart')) ?>"><?= icon('box') ?> <?= e(__('View cart')) ?> · <?= e($cartCount) ?></a>
<?php endif; ?>
