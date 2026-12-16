<?php
/** Add or edit a menu item with live image preview (P1-MENU-02, ADM-02). */
$item = $item ?? null;
$categories = $categories ?? [];
$groups = $groups ?? [];
$tags = $tags ?? [];
$itemTags = $itemTags ?? [];
$itemGroups = $itemGroups ?? [];
$stockItems = $stockItems ?? [];
$isEdit = $item !== null;
$v = $isEdit ? [
    'name' => $item['name'], 'name_ur' => $item['name_ur'] ?? '', 'description' => $item['description'], 'description_ur' => $item['description_ur'] ?? '', 'price' => \App\Core\Money::toInput((int) $item['price_paisa']), 'stock_item_id' => $item['stock_item_id'] ?? '',
    'category_id' => $item['category_id'], 'fulfilment_source' => $item['fulfilment_source'],
    'availability' => $item['availability'], 'is_counter_shelf' => (int) $item['is_counter_shelf'], 'barcode' => $item['barcode'],
] : array_fill_keys(['name', 'name_ur', 'description', 'description_ur', 'price', 'category_id', 'fulfilment_source', 'availability', 'is_counter_shelf', 'barcode', 'stock_item_id'], '');
?>
<div class="page-head"><h1><?= $isEdit ? 'Edit item' : 'Add item' ?></h1><a class="btn btn--ghost" href="<?= e(url('/admin/menu')) ?>">Back to menu</a></div>
<form method="post" action="<?= e($isEdit ? url('/admin/menu/items/' . $item['id']) : url('/admin/menu/items')) ?>" enctype="multipart/form-data" class="admin-panels with-side">
    <?= csrf_field() ?>
    <div class="stack">
        <section class="card">
            <h2>Basics</h2>
            <div class="field">
                <label for="name">Name *</label>
                <input type="text" id="name" name="name" value="<?= old('name', $v['name']) ?>" <?= invalid('name') ?>>
                <?= error('name') ?>
            </div>
            <div class="field">
                <label for="name_ur">Name (Urdu)</label>
                <input type="text" id="name_ur" name="name_ur" value="<?= old('name_ur', (string) $v['name_ur']) ?>">
                <p class="field-hint">Shown to customers who choose Urdu. Leave blank to fall back to English.</p>
            </div>
            <div class="field">
                <label for="description">Description</label>
                <textarea id="description" name="description" rows="2"><?= old('description', (string) $v['description']) ?></textarea>
            </div>
            <div class="field">
                <label for="description_ur">Description (Urdu)</label>
                <textarea id="description_ur" name="description_ur" rows="2"><?= old('description_ur', (string) $v['description_ur']) ?></textarea>
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="price">Price (Rs) *</label>
                    <input type="text" id="price" name="price" inputmode="decimal" value="<?= old('price', $v['price']) ?>" <?= invalid('price') ?>>
                    <?= error('price') ?>
                </div>
                <div class="field">
                    <label for="category_id">Category *</label>
                    <select id="category_id" name="category_id" <?= invalid('category_id') ?>>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?= (int) $category['id'] ?>" <?= selected((string) old('category_id', (string) $v['category_id']) === (string) $category['id']) ?>><?= e($category['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= error('category_id') ?>
                </div>
                <div class="field">
                    <label for="fulfilment_source">Fulfilment source *</label>
                    <select id="fulfilment_source" name="fulfilment_source">
                        <option value="kitchen" <?= selected((string) old('fulfilment_source', $v['fulfilment_source'] ?: 'kitchen') === 'kitchen') ?>>Kitchen — cooked or assembled</option>
                        <option value="inventory" <?= selected((string) old('fulfilment_source', $v['fulfilment_source']) === 'inventory') ?>>Inventory — handed over from stock</option>
                    </select>
                </div>
                <div class="field">
                    <label for="availability">Sold where?</label>
                    <select id="availability" name="availability">
                        <option value="app_and_counter" <?= selected((string) old('availability', $v['availability'] ?: 'app_and_counter') === 'app_and_counter') ?>>Counter and app</option>
                        <option value="counter_only" <?= selected((string) old('availability', $v['availability']) === 'counter_only') ?>>Counter only</option>
                    </select>
                    <p class="field-hint">A counter-only item does not appear on the customer menu.</p>
                </div>
            </div>
            <div class="field">
                <label for="stock_item_id">Linked stock item</label>
                <select id="stock_item_id" name="stock_item_id">
                    <option value="">No direct stock link (recipe only)</option>
                    <?php foreach ($stockItems as $stockItem): ?>
                        <option value="<?= (int) $stockItem['id'] ?>" <?= selected((string) old('stock_item_id', (string) $v['stock_item_id']) === (string) $stockItem['id']) ?>><?= e($stockItem['name']) ?> (<?= e($stockItem['unit']) ?>)<?= (int) $stockItem['is_active'] ? '' : ' — deactivated' ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="field-hint">For inventory items handed over from stock. Recipe ingredients are edited on the
                <?php if ($isEdit): ?><a href="<?= e(url('/admin/stock#recipe-' . $item['id'])) ?>">Stock page for this item</a><?php else: ?><a href="<?= e(url('/admin/stock')) ?>">Stock page</a><?php endif; ?>.</p>
            </div>
            <div class="field">
                <label><input type="checkbox" name="is_counter_shelf" value="1" <?= checked((bool) old('is_counter_shelf', $v['is_counter_shelf'])) ?>> Counter shelf item — shows in the Quick Add panel</label>
            </div>
            <div class="field">
                <label for="barcode">Barcode <span class="muted">(optional, for the shelf scanner)</span></label>
                <input type="text" id="barcode" name="barcode" value="<?= old('barcode', (string) $v['barcode']) ?>" <?= invalid('barcode') ?>>
                <?= error('barcode') ?>
            </div>
        </section>
        <section class="card">
            <h2>Option groups</h2>
            <p class="field-hint">Required groups must be chosen before the item can be added to a cart.</p>
            <?php foreach ($groups as $group): ?>
                <label class="option-row">
                    <input type="checkbox" name="option_group_ids[]" value="<?= (int) $group['id'] ?>" <?= checked(in_array((int) $group['id'], $itemGroups, true)) ?>>
                    <span><strong><?= e($group['name']) ?></strong> — <?= $group['is_required'] ? 'required' : 'optional' ?>, <?= $group['selection'] ?> choice (<?= count($group['options']) ?> options)</span>
                </label>
            <?php endforeach; ?>
            <?php if ($groups === []): ?><p class="muted">No option groups yet. Create them under the Option groups tab first.</p><?php endif; ?>
        </section>
    </div>
    <div class="stack">
        <section class="card">
            <h2>Image</h2>
            <div class="field">
                <label for="image">JPG, PNG or WebP up to 2 MB</label>
                <input type="file" id="image" name="image" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                <p class="field-error" id="image-error" hidden></p>
            </div>
            <img id="image-preview" alt="Preview of the chosen image" style="max-width:280px;border-radius:var(--radius-input)<?= $isEdit && $item['image_path'] ? '' : ';display:none' ?>"
                 src="<?= $isEdit && $item['image_path'] ? e(url('/uploads/' . $item['image_path'])) : '' ?>">
        </section>
        <section class="card">
            <h2>Tags</h2>
            <p class="field-hint">Dietary and allergen tags show on the item card and detail view.</p>
            <?php foreach ($tags as $tag): ?>
                <label class="option-row"><input type="checkbox" name="tag_ids[]" value="<?= (int) $tag['id'] ?>" <?= checked(in_array((int) $tag['id'], $itemTags, true)) ?>><span><?= e($tag['name']) ?></span></label>
            <?php endforeach; ?>
        </section>
        <section class="card">
            <button class="btn btn--primary btn--block"><?= $isEdit ? 'Save item' : 'Add item' ?></button>
            <p class="field-hint">Changes apply to new orders only — past orders keep their copies.</p>
        </section>
    </div>
</form>
<script nonce="<?= e(csp_nonce()) ?>">
// Live preview before saving (ADM-02) plus a client-side size guard.
document.getElementById('image').addEventListener('change', (event) => {
    const file = event.target.files[0];
    const preview = document.getElementById('image-preview');
    const errorEl = document.getElementById('image-error');
    errorEl.hidden = true;
    if (!file) { preview.style.display = 'none'; return; }
    if (file.size > 2 * 1024 * 1024) {
        errorEl.textContent = 'That file is over 2 MB. Choose a smaller image.';
        errorEl.hidden = false;
        event.target.value = '';
        preview.style.display = 'none';
        return;
    }
    preview.src = URL.createObjectURL(file);
    preview.style.display = 'block';
});
</script>
