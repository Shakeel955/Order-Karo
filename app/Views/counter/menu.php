<?php
/** Counter menu: everything the counter can sell, including counter-only items. */
$catalog = $catalog ?? [];
$q = $q ?? '';
$combos = $combos ?? [];
?>
<form class="search-form" method="get" action="<?= e(url('/counter/menu')) ?>" role="search">
    <label class="visually-hidden" for="counter-q">Search counter menu</label>
    <input id="counter-q" type="search" name="q" value="<?= e($q) ?>" placeholder="Search items">
    <button class="btn btn--secondary btn--small">Search</button>
    <a class="btn btn--primary btn--small" href="<?= e(url('/counter/orders/new')) ?>">New walk-in order</a>
</form>
<?php if ($catalog === []): ?><div class="empty"><p>Nothing matches that search.</p></div><?php endif; ?>
<?php if ($combos !== []): ?>
    <section>
        <h2 class="section-title">Combos</h2>
        <div class="menu-grid">
            <?php foreach ($combos as $combo): ?>
                <article class="menu-card"><div class="menu-card-body">
                    <h3><?= e($combo['name']) ?></h3>
                    <?php if (!empty($combo['description'])): ?><p class="muted"><?= e($combo['description']) ?></p><?php endif; ?>
                    <p class="muted">
                        <?php foreach ($combo['components'] as $component): ?>
                            <?= e($component['menu_item_id'] ? $component['quantity'] . ' × ' . $component['item_name'] : 'Choose ' . max(1, (int) $component['choice_count']) . ' · ' . $component['category_name']) ?><br>
                        <?php endforeach; ?>
                    </p>
                    <div class="row-between">
                        <strong><?= e(money($combo['price_paisa'])) ?></strong>
                        <a class="btn btn--primary btn--small" href="<?= e(url('/counter/orders/new')) ?>">Add in new order</a>
                    </div>
                </div></article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
<?php foreach ($catalog as $category): ?>
    <section>
        <h2 class="section-title"><?= e($category['name']) ?></h2>
        <div class="menu-grid">
            <?php foreach ($category['items'] as $item): ?>
                <article class="menu-card<?= $item['sold_out'] ? ' is-sold-out' : '' ?>">
                    <div class="menu-card-body">
                        <h3><?= e($item['name']) ?></h3>
                        <?php if (!empty($item['description'])): ?><p class="muted"><?= e($item['description']) ?></p><?php endif; ?>
                        <p class="muted"><?= e(money($item['price_paisa'])) ?> · <?= $item['fulfilment_source'] === 'inventory' ? 'Inventory' : 'Kitchen' ?><?= !empty($item['is_counter_only']) ? ' · Counter only' : '' ?><?= !empty($item['barcode']) ? ' · Barcode ' . e($item['barcode']) : '' ?></p>
                        <?php if ($item['tags'] !== []): ?>
                            <p class="tag-row"><?php foreach ($item['tags'] as $tag): ?><span class="chip chip--cream"><?= e($tag['name']) ?></span><?php endforeach; ?></p>
                        <?php endif; ?>
                        <?php if ($item['sold_out']): ?><span class="badge badge--terracotta"><?= icon('alert-circle') ?> Sold out</span><?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endforeach; ?>
