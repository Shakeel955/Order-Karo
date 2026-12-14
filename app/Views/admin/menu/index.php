<?php
/** Menu and master data: tabs for items, categories, option groups, tags, deactivated (mockup 16). */
$items = $items ?? [];
$categories = $categories ?? [];
$groups = $groups ?? [];
$tags = $tags ?? [];
$deactivated = $deactivated ?? [];
$editGroup = $editGroup ?? null;
if ($tab === 'deactivated') { $items = $deactivated['items'] ?? []; }
$tab = $tab ?? 'items';
$q = $q ?? '';
$statusOf = static fn (array $item): string => (int) $item['manual_sold_out'] ? 'sold_out' : ((int) $item['auto_sold_out'] ? 'zero_stock' : 'available');
$qs = static fn (string $t): string => url('/admin/menu?' . http_build_query(array_filter(['tab' => $t !== 'items' ? $t : null, 'q' => $q !== '' ? $q : null])));
?>
<div class="page-head">
    <h1>Menu and master data</h1>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/menu/import')) ?>">Import CSV</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/menu/export')) ?>">Export CSV</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/stock')) ?>">Stock &amp; recipes</a>
        <a class="btn btn--primary" href="<?= e(url('/admin/menu/items/new')) ?>">Add item</a>
    </div>
</div>

<div class="filter-row">
    <?php foreach (['items', 'categories', 'groups', 'tags', 'deactivated'] as $t): ?>
        <a class="filter-chip<?= $tab === $t ? ' is-active' : '' ?>" href="<?= e($qs($t)) ?>"><?= ucfirst($t) ?></a>
    <?php endforeach; ?>
    <form class="search" style="display:inline-flex" method="get" action="<?= e(url('/admin/menu')) ?>">
        <input type="hidden" name="tab" value="<?= e($tab) ?>">
        <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search items" aria-label="Search items">
        <button class="btn btn--ghost btn--small">Search</button>
    </form>
</div>

<?php if ($tab === 'items' || $tab === 'deactivated'): ?>
    <div class="table-wrap"><table class="table" id="items-table">
        <thead><tr><th scope="col">Item</th><th scope="col">Category</th><th scope="col">Source</th><th scope="col">Price</th><th scope="col">Status</th><th scope="col">Actions</th></tr></thead>
        <tbody data-reorder="item">
        <?php if ($items === []): ?>
            <tr><td colspan="6"><div class="empty"><?= icon('menu') ?><p>No items match. <?= $q !== '' ? 'Try another search.' : 'Add the first item to get started.' ?></p></div></td></tr>
        <?php endif; ?>
        <?php foreach ($items as $item): ?>
            <tr data-id="<?= (int) $item['id'] ?>">
                <td><strong><?= e($item['name']) ?></strong><?= !empty($item['name_ur']) ? ' · ' . e($item['name_ur']) : '' ?><?= $item['is_counter_shelf'] ? ' <span class="badge badge--outline">Shelf</span>' : '' ?></td>
                <td><?= e($item['category_name']) ?></td>
                <td><?= e(ucfirst((string) $item['fulfilment_source'])) ?></td>
                <td class="num"><?= e(money($item['price_paisa'])) ?></td>
                <td>
                    <?php if (!(int) $item['is_active']): ?>
                        <span class="badge badge--terracotta"><?= icon('alert-circle') ?> Deactivated</span>
                    <?php elseif ($statusOf($item) === 'sold_out'): ?>
                        <span class="badge badge--terracotta"><?= icon('alert-circle') ?> Sold out</span>
                    <?php elseif ($statusOf($item) === 'zero_stock'): ?>
                        <span class="badge badge--amber"><?= icon('clock') ?> Zero stock</span>
                    <?php else: ?>
                        <span class="badge badge--olive"><?= icon('check-circle') ?> Available</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ((int) $item['is_active']): ?>
                        <a href="<?= e(url('/admin/menu/items/' . $item['id'])) ?>">Edit</a> ·
                        <a href="<?= e(url('/admin/stock#recipe-' . $item['id'])) ?>">Recipe</a> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/items/' . $item['id'] . '/duplicate')) ?>"><?= csrf_field() ?><button class="linklike">Duplicate</button></form> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/items/' . $item['id'] . '/sold-out')) ?>"><?= csrf_field() ?><button class="linklike"><?= (int) $item['manual_sold_out'] ? 'Mark available' : 'Mark sold out' ?></button></form> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/items/' . $item['id'] . '/delete')) ?>" onsubmit="return OK.confirmDialog('Delete this item? Only possible when it was never ordered.')"><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/items/' . $item['id'] . '/deactivate')) ?>"><?= csrf_field() ?><button class="linklike">Deactivate</button></form>
                    <?php else: ?>
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/items/' . $item['id'] . '/restore')) ?>"><?= csrf_field() ?><button class="linklike">Restore</button></form> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/items/' . $item['id'] . '/delete')) ?>" onsubmit="return OK.confirmDialog('Delete this item permanently?')"><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>

<?php if ($tab === 'categories'): ?>
    <div class="admin-panels with-side">
        <div class="table-wrap"><table class="table">
            <thead><tr><th scope="col">Category</th><th scope="col">Items</th><th scope="col">Menu</th><th scope="col">Actions</th></tr></thead>
            <tbody data-reorder="category">
            <?php foreach ($categories as $category): ?>
                <tr data-id="<?= (int) $category['id'] ?>">
                    <td><strong><?= e($category['name']) ?></strong><?= !empty($category['name_ur']) ? '<br><span class="muted">' . e($category['name_ur']) . '</span>' : '' ?></td>
                    <td class="num"><?= (int) ($category['item_count'] ?? 0) ?></td>
                    <td><?= (int) $category['is_hidden'] ? '<span class="badge badge--slate">Hidden</span>' : '<span class="badge badge--olive">Shown</span>' ?></td>
                    <td>
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/categories/' . $category['id'])) ?>"><?= csrf_field() ?><input type="text" name="name" value="<?= e($category['name']) ?>" style="width:130px" aria-label="Category name"> <input type="text" name="name_ur" value="<?= e($category['name_ur'] ?? '') ?>" style="width:130px" placeholder="Urdu name" aria-label="Category Urdu name"> <button class="btn btn--ghost btn--small">Save</button></form>
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/categories/' . $category['id'] . '/' . ((int) $category['is_hidden'] ? 'show' : 'hide'))) ?>"><?= csrf_field() ?><button class="linklike"><?= (int) $category['is_hidden'] ? 'Show' : 'Hide' ?></button></form> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/categories/' . $category['id'] . '/delete')) ?>" onsubmit="return OK.confirmDialog('Delete this category? Only possible when it has no items.')"><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/categories/' . $category['id'] . '/deactivate')) ?>"><?= csrf_field() ?><button class="linklike">Deactivate</button></form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <section class="card side-panel">
            <h2>Add category</h2>
            <form method="post" action="<?= e(url('/admin/menu/categories')) ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="cat-name">Name</label>
                    <input type="text" id="cat-name" name="name" required>
                </div>
                <div class="field">
                    <label for="cat-name-ur">Name (Urdu)</label>
                    <input type="text" id="cat-name-ur" name="name_ur">
                </div>
                <button class="btn btn--primary">Add category</button>
            </form>
        </section>
    </div>
<?php endif; ?>

<?php if ($tab === 'groups'): ?>
    <div class="admin-panels with-side">
        <div class="stack">
        <?php foreach ($groups as $group): ?>
            <section class="card">
                <div class="row-between">
                    <h2 style="margin:0"><?= e($group['name']) ?><?= !empty($group['name_ur']) ? ' · ' . e($group['name_ur']) : '' ?> <span class="badge badge--<?= $group['is_required'] ? 'terracotta' : 'slate' ?>"><?= $group['is_required'] ? 'Required' : 'Optional' ?> · <?= $group['selection'] ?></span></h2>
                    <span>
                        <a href="<?= e(url('/admin/menu?tab=groups&edit=' . $group['id'])) ?>">Edit</a> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/option-groups/' . $group['id'] . '/delete')) ?>" onsubmit="return OK.confirmDialog('Delete this group? Only possible when no item offers it.')"><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/option-groups/' . $group['id'] . '/deactivate')) ?>"><?= csrf_field() ?><button class="linklike">Deactivate</button></form>
                    </span>
                </div>
                <table class="table">
                    <tbody>
                    <?php foreach ($group['options'] as $option): ?>
                        <tr><td><?= e($option['name']) ?><?= !empty($option['name_ur']) ? ' · ' . e($option['name_ur']) : '' ?></td><td class="num"><?= (int) $option['price_add_on_paisa'] > 0 ? '+Rs ' . \App\Core\Money::toInput((int) $option['price_add_on_paisa']) : 'Rs 0' ?></td><td><a href="<?= e(url('/admin/stock#option-' . $option['id'])) ?>">Ingredients</a></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endforeach; ?>
        </div>
        <section class="card side-panel">
            <?php if ($editGroup !== null): ?>
                <h2>Edit option group</h2>
                <form method="post" action="<?= e(url('/admin/menu/option-groups/' . $editGroup['id'])) ?>">
                    <?= csrf_field() ?>
                    <div class="field"><label for="g-name">Name</label><input type="text" id="g-name" name="name" required value="<?= e($editGroup['name']) ?>"></div>
                    <div class="field"><label for="g-name-ur">Name (Urdu)</label><input type="text" id="g-name-ur" name="name_ur" value="<?= e($editGroup['name_ur'] ?? '') ?>"></div>
                    <div class="field"><label for="g-selection">Selection</label>
                        <select id="g-selection" name="selection">
                            <option value="single" <?= selected($editGroup['selection'] === 'single') ?>>Single choice</option>
                            <option value="multiple" <?= selected($editGroup['selection'] === 'multiple') ?>>Multiple choice</option>
                        </select></div>
                    <div class="field"><label><input type="checkbox" name="is_required" value="1" <?= checked((bool) $editGroup['is_required']) ?>> Required</label></div>
                    <div class="field"><label>Options (one per line: name, price add-on, Urdu name)</label>
                        <textarea name="options_text" rows="5"><?php foreach ($editGroup['options'] as $option): ?><?= e($option['name']) ?>, <?= e(\App\Core\Money::toInput((int) $option['price_add_on_paisa'])) ?><?= !empty($option['name_ur']) ? ', ' . e($option['name_ur']) : '' ?>&#10;<?php endforeach; ?></textarea>
                        <p class="field-hint">Removing a line removes that option (used options are deactivated, past orders keep their copies).</p></div>
                    <button class="btn btn--primary">Save group</button>
                    <a class="btn btn--ghost" href="<?= e(url('/admin/menu?tab=groups')) ?>">Cancel</a>
                </form>
            <?php else: ?>
                <h2>Add option group</h2>
                <form method="post" action="<?= e(url('/admin/menu/option-groups')) ?>">
                    <?= csrf_field() ?>
                    <div class="field"><label for="g-name">Name</label><input type="text" id="g-name" name="name" required></div>
                    <div class="field"><label for="g-name-ur">Name (Urdu)</label><input type="text" id="g-name-ur" name="name_ur"></div>
                    <div class="field"><label for="g-selection">Selection</label>
                        <select id="g-selection" name="selection"><option value="single">Single choice</option><option value="multiple">Multiple choice</option></select></div>
                    <div class="field"><label><input type="checkbox" name="is_required" value="1"> Required</label></div>
                    <div class="field"><label>Options (one per line: name, price add-on, Urdu name)</label>
                        <textarea name="options_text" rows="4" placeholder="White bread, 0&#10;Brown bread, 0, براؤن بریڈ"></textarea></div>
                    <button class="btn btn--primary">Add group</button>
                </form>
            <?php endif; ?>
        </section>
    </div>
    <script>
    // The textarea's lines become the options array the controller reads.
    document.querySelector('form [name=options_text]')?.closest('form')?.addEventListener('submit', (event) => {
        const lines = event.target.querySelector('[name=options_text]').value.split('\n').map((l) => l.trim()).filter(Boolean);
        const host = document.createElement('div');
        lines.forEach((line, index) => {
            const parts = line.split(',').map((part) => part.trim());
            const name = parts[0] || '';
            const price = parts.length > 1 && /^\d+(\.\d+)?$/.test(parts[1]) ? parts[1] : '0';
            const nameUr = parts.slice(price === '0' && parts.length > 1 && !/^\d/.test(parts[1]) ? 1 : 2).join(', ');
            const add = (field, value) => {
                const input = document.createElement('input');
                input.type = 'hidden'; input.name = 'options[' + index + '][' + field + ']'; input.value = value;
                host.appendChild(input);
            };
            add('name', name);
            add('price_add_on', price || '0');
            add('name_ur', nameUr);
        });
        event.target.appendChild(host);
    });
    </script>
<?php endif; ?>

<?php if ($tab === 'tags'): ?>
    <div class="admin-panels with-side">
        <div class="table-wrap"><table class="table">
            <thead><tr><th scope="col">Tag</th><th scope="col">Items</th><th scope="col">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($tags as $tag): ?>
                <tr>
                    <td><strong><?= e($tag['name']) ?></strong><?= !empty($tag['name_ur']) ? ' · ' . e($tag['name_ur']) : '' ?></td>
                    <td class="num"><?= (int) $tag['item_count'] ?></td>
                    <td>
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/tags/' . $tag['id'])) ?>"><?= csrf_field() ?><input type="text" name="name" value="<?= e($tag['name']) ?>" style="width:130px" aria-label="Tag name"> <input type="text" name="name_ur" value="<?= e($tag['name_ur'] ?? '') ?>" style="width:130px" placeholder="Urdu name" aria-label="Tag Urdu name"> <button class="btn btn--ghost btn--small">Save</button></form> ·
                        <form class="inline-form" method="post" action="<?= e(url('/admin/menu/tags/' . $tag['id'] . '/delete')) ?>" onsubmit="return OK.confirmDialog('Delete this tag?')"><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <section class="card side-panel">
            <h2>Add tag</h2>
            <form method="post" action="<?= e(url('/admin/menu/tags')) ?>">
                <?= csrf_field() ?>
                <div class="field"><label for="tag-name">Name</label><input type="text" id="tag-name" name="name" required placeholder="e.g. Contains nuts"></div>
                <div class="field"><label for="tag-name-ur">Name (Urdu)</label><input type="text" id="tag-name-ur" name="name_ur"></div>
                <button class="btn btn--primary">Add tag</button>
            </form>
        </section>
    </div>
<?php endif; ?>

<?php if ($tab === 'deactivated' && !empty($deactivated['categories'])): ?>
    <h2 class="section-title">Deactivated categories</h2>
    <div class="table-wrap"><table class="table"><tbody>
        <?php foreach ($deactivated['categories'] as $category): ?>
            <tr><td><strong><?= e($category['name']) ?></strong><?= !empty($category['name_ur']) ? '<br><span class="muted">' . e($category['name_ur']) . '</span>' : '' ?></td>
                <td class="num"><?= (int) $category['item_count'] ?> items</td>
                <td><form class="inline-form" method="post" action="<?= e(url('/admin/menu/categories/' . $category['id'] . '/restore')) ?>"><?= csrf_field() ?><button class="linklike">Restore</button></form></td></tr>
        <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
<?php if ($tab === 'deactivated' && !empty($deactivated['groups'])): ?>
    <h2 class="section-title">Deactivated option groups</h2>
    <div class="table-wrap"><table class="table"><tbody>
        <?php foreach ($deactivated['groups'] as $group): ?>
            <tr><td><strong><?= e($group['name']) ?></strong></td>
                <td class="num"><?= (int) $group['item_count'] ?> items offer it</td>
                <td><form class="inline-form" method="post" action="<?= e(url('/admin/menu/option-groups/' . $group['id'] . '/restore')) ?>"><?= csrf_field() ?><button class="linklike">Restore</button></form></td></tr>
        <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
<?php if ($tab === 'deactivated' && $items === [] && empty($deactivated['categories']) && empty($deactivated['groups'])): ?>
    <div class="empty"><?= icon('archive') ?><p>Nothing is deactivated.</p></div>
<?php endif; ?>

<script>
// Up/down reorder buttons for categories and items (ADM-03): sends the new id order.
document.querySelectorAll('[data-reorder]').forEach((tbody) => {
    const type = tbody.dataset.reorder;
    tbody.querySelectorAll('tr[data-id]').forEach((row) => {
        if (true) {
            const actions = row.querySelector('td:last-child');
            if (actions) {
                const up = document.createElement('button');
                up.className = 'linklike'; up.textContent = '↑'; up.title = 'Move up';
                up.addEventListener('click', () => moveRow(row, -1));
                const down = document.createElement('button');
                down.className = 'linklike'; down.textContent = '↓'; down.title = 'Move down';
                down.addEventListener('click', () => moveRow(row, 1));
                actions.prepend(down, ' ', up, ' ');
            }
        }
    });
    function moveRow(row, delta) {
        const rows = [...tbody.querySelectorAll('tr[data-id]')];
        const index = rows.indexOf(row);
        const target = index + delta;
        if (target < 0 || target >= rows.length) return;
        tbody.insertBefore(row, delta < 0 ? rows[target] : rows[target].nextSibling);
        const ids = [...tbody.querySelectorAll('tr[data-id]')].map((r) => r.dataset.id);
        OK.api('/admin/menu/reorder', { method: 'POST', data: { type, ids } })
            .then(() => OK.toast('Order saved.', 'success'))
            .catch(() => {});
    }
});
</script>
