<?php
/** Combos, promo codes, happy hours and the promo report (P4-PRM). */
$combos = $combos ?? [];
$promos = $promos ?? [];
$happyHours = $happyHours ?? [];
$report = $report ?? [];
$menuItems = $menuItems ?? [];
$categories = $categories ?? [];
$days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
$activeBadge = static fn (array $row): string => (int) $row['is_active']
    ? '<span class="badge badge--olive">' . icon('check-circle') . ' Active</span>'
    : '<span class="badge badge--terracotta">' . icon('alert-circle') . ' Deactivated</span>';
$activeForm = static function (string $path, array $row): string {
    return '<form class="inline-form" method="post" action="' . e(url($path)) . '">' . csrf_field()
        . '<input type="hidden" name="is_active" value="' . ((int) $row['is_active'] ? '0' : '1') . '">'
        . '<button class="linklike">' . ((int) $row['is_active'] ? 'Deactivate' : 'Restore') . '</button></form>';
};
$comboFields = static function (?array $combo) use ($menuItems, $categories): void {
    $itemQty = [];
    $categoryChoice = [];
    foreach ($combo['components'] ?? [] as $component) {
        if (!empty($component['menu_item_id'])) {
            $itemQty[(int) $component['menu_item_id']] = (int) $component['quantity'];
        }
        if (!empty($component['category_id'])) {
            $categoryChoice[(int) $component['category_id']] = max(1, (int) $component['choice_count']);
        }
    }
    ?>
    <div class="grid-2">
        <div class="field"><label>Name * <input type="text" name="name" required maxlength="120" value="<?= e($combo['name'] ?? '') ?>"></label></div>
        <div class="field"><label>Name (Urdu) <input type="text" name="name_ur" maxlength="160" value="<?= e($combo['name_ur'] ?? '') ?>"></label></div>
        <div class="field"><label>Bundle price (Rs) * <input type="text" name="price" inputmode="decimal" required value="<?= $combo ? e(\App\Core\Money::toInput((int) $combo['price_paisa'])) : '' ?>"></label></div>
        <div class="field"><label>Sort order <input type="number" name="sort_order" step="1" value="<?= e($combo['sort_order'] ?? 0) ?>"></label></div>
        <div class="field"><label>Description <input type="text" name="description" maxlength="500" value="<?= e($combo['description'] ?? '') ?>"></label></div>
        <div class="field"><label>Description (Urdu) <input type="text" name="description_ur" maxlength="800" value="<?= e($combo['description_ur'] ?? '') ?>"></label></div>
    </div>
    <fieldset class="option-group"><legend>Fixed items in the bundle</legend>
        <?php foreach ($menuItems as $item): ?>
            <div class="row-between">
                <label class="option-row"><input type="checkbox" name="item_ids[]" value="<?= (int) $item['id'] ?>" <?= checked(isset($itemQty[(int) $item['id']])) ?>>
                <span><?= e($item['name']) ?> <span class="muted">(<?= e($item['category_name']) ?> · <?= e(money($item['price_paisa'])) ?>)</span></span></label>
                <label>Qty <input type="number" name="item_quantity[<?= (int) $item['id'] ?>]" min="1" step="1" style="width:70px" value="<?= e($itemQty[(int) $item['id']] ?? 1) ?>"></label>
            </div>
        <?php endforeach; ?>
        <?php if ($menuItems === []): ?><p class="muted">No menu items yet.</p><?php endif; ?>
    </fieldset>
    <fieldset class="option-group"><legend>Category choices (customer picks)</legend>
        <?php foreach ($categories as $category): ?>
            <div class="row-between">
                <label class="option-row"><input type="checkbox" name="category_ids[]" value="<?= (int) $category['id'] ?>" <?= checked(isset($categoryChoice[(int) $category['id']])) ?>>
                <span>Choose from <?= e($category['name']) ?></span></label>
                <label>Choices <input type="number" name="category_choice_count[<?= (int) $category['id'] ?>]" min="1" step="1" style="width:70px" value="<?= e($categoryChoice[(int) $category['id']] ?? 1) ?>"></label>
            </div>
        <?php endforeach; ?>
    </fieldset>
    <input type="hidden" name="is_active" value="0">
    <label class="option-row"><input type="checkbox" name="is_active" value="1" <?= checked($combo === null || (bool) $combo['is_active']) ?>><span>On sale</span></label>
    <?php
};
$promoFields = static function (?array $promo) use ($menuItems, $categories): void {
    $value = $promo === null ? '' : ($promo['kind'] === 'fixed'
        ? \App\Core\Money::toInput((int) $promo['value']) : (string) $promo['value']);
    ?>
    <div class="grid-2">
        <div class="field"><label>Code * <input type="text" name="code" required maxlength="40" value="<?= e($promo['code'] ?? '') ?>" placeholder="e.g. STUDENT10"></label></div>
        <div class="field"><label>Kind
            <select name="kind">
                <option value="percent" <?= selected(($promo['kind'] ?? 'percent') === 'percent') ?>>Percentage off</option>
                <option value="fixed" <?= selected(($promo['kind'] ?? '') === 'fixed') ?>>Fixed amount off (Rs)</option>
            </select></label></div>
        <div class="field"><label>Value * <span class="muted">(percent, or rupees for fixed)</span>
            <input type="text" name="value" inputmode="decimal" required value="<?= e($value) ?>"></label></div>
        <div class="field"><label>Minimum order (Rs) <input type="text" name="minimum_order" inputmode="decimal" value="<?= $promo ? e(\App\Core\Money::toInput((int) $promo['minimum_order_paisa'])) : '0' ?>"></label></div>
        <div class="field"><label>Starts <input type="datetime-local" name="starts_at" value="<?= e(\App\Core\Clock::toLocalInput($promo['starts_at'] ?? null)) ?>"></label></div>
        <div class="field"><label>Ends <input type="datetime-local" name="ends_at" value="<?= e(\App\Core\Clock::toLocalInput($promo['ends_at'] ?? null)) ?>"></label></div>
        <div class="field"><label>Total use limit <input type="number" name="total_use_limit" min="1" step="1" value="<?= e($promo['total_use_limit'] ?? '') ?>" placeholder="No limit"></label></div>
        <div class="field"><label>Per-customer limit <input type="number" name="per_customer_limit" min="1" step="1" value="<?= e($promo['per_customer_limit'] ?? '') ?>" placeholder="No limit"></label></div>
        <div class="field"><label>Only this item
            <select name="menu_item_id"><option value="">Whole order</option>
            <?php foreach ($menuItems as $item): ?><option value="<?= (int) $item['id'] ?>" <?= selected((string) ($promo['menu_item_id'] ?? '') === (string) $item['id']) ?>><?= e($item['name']) ?></option><?php endforeach; ?>
            </select></label></div>
        <div class="field"><label>Only this category
            <select name="category_id"><option value="">Whole order</option>
            <?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= selected((string) ($promo['category_id'] ?? '') === (string) $category['id']) ?>><?= e($category['name']) ?></option><?php endforeach; ?>
            </select></label></div>
    </div>
    <label class="option-row"><input type="checkbox" name="combine_with_account_discount" value="1" <?= checked(!empty($promo['combine_with_account_discount'])) ?>><span>Can combine with student/staff discount</span></label>
    <label class="option-row"><input type="checkbox" name="combine_with_happy_hour" value="1" <?= checked(!empty($promo['combine_with_happy_hour'])) ?>><span>Can combine with happy hour</span></label>
    <input type="hidden" name="is_active" value="0">
    <label class="option-row"><input type="checkbox" name="is_active" value="1" <?= checked($promo === null || (bool) $promo['is_active']) ?>><span>Active</span></label>
    <?php
};
$happyFields = static function (?array $hour) use ($menuItems, $categories, $days): void {
    $selectedDays = array_map('intval', explode(',', (string) ($hour['days'] ?? '')));
    ?>
    <div class="grid-2">
        <div class="field"><label>Name * <input type="text" name="name" required maxlength="120" value="<?= e($hour['name'] ?? '') ?>" placeholder="e.g. Afternoon chai hour"></label></div>
        <div class="field"><label>Discount % * <input type="number" name="discount_pct" min="1" max="90" step="1" required value="<?= e($hour['discount_pct'] ?? '') ?>"></label></div>
        <div class="field"><label>Start time * <input type="time" name="start_time" required value="<?= e($hour['start_time'] ?? '') ?>"></label></div>
        <div class="field"><label>End time * <input type="time" name="end_time" required value="<?= e($hour['end_time'] ?? '') ?>"></label></div>
        <div class="field"><label>Item
            <select name="menu_item_id"><option value="">Choose a category instead</option>
            <?php foreach ($menuItems as $item): ?><option value="<?= (int) $item['id'] ?>" <?= selected((string) ($hour['menu_item_id'] ?? '') === (string) $item['id']) ?>><?= e($item['name']) ?></option><?php endforeach; ?>
            </select></label></div>
        <div class="field"><label>Category
            <select name="category_id"><option value="">Choose an item instead</option>
            <?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= selected((string) ($hour['category_id'] ?? '') === (string) $category['id']) ?>><?= e($category['name']) ?></option><?php endforeach; ?>
            </select></label></div>
    </div>
    <fieldset class="option-group"><legend>Days *</legend>
        <?php foreach ($days as $day => $name): ?>
            <label class="option-row"><input type="checkbox" name="days[]" value="<?= e($day) ?>" <?= checked(in_array($day, $selectedDays, true)) ?>><span><?= e($name) ?></span></label>
        <?php endforeach; ?>
    </fieldset>
    <input type="hidden" name="is_active" value="0">
    <label class="option-row"><input type="checkbox" name="is_active" value="1" <?= checked($hour === null || (bool) $hour['is_active']) ?>><span>Active</span></label>
    <?php
};
?>
<div class="page-head">
    <div><h1>Promotions</h1><p class="muted">Combos, promo codes and happy hours. Discount rules are checked again when the order is placed.</p></div>
    <div class="page-actions"><a class="btn btn--secondary" href="<?= e(url('/admin/reports/promo')) ?>">Promo report</a></div>
</div>

<div class="filter-row">
    <a class="filter-chip" href="#combos">Combos</a>
    <a class="filter-chip" href="#promo-codes">Promo codes</a>
    <a class="filter-chip" href="#happy-hours">Happy hours</a>
    <a class="filter-chip" href="#promo-report">Promo report</a>
</div>

<section class="card stack" id="combos">
    <h2>Combos</h2>
    <?php if ($combos === []): ?><p class="muted">No combos yet.</p><?php endif; ?>
    <?php foreach ($combos as $combo): ?>
        <div class="stack-small">
            <div class="row-between">
                <strong><?= e($combo['name']) ?><?= !empty($combo['name_ur']) ? ' · ' . e($combo['name_ur']) : '' ?></strong>
                <span><?= e(money($combo['price_paisa'])) ?> <?= $activeBadge($combo) ?></span>
            </div>
            <p class="muted">
            <?php foreach ($combo['components'] as $component): ?>
                <?= !empty($component['menu_item_id'])
                    ? e($component['quantity']) . ' × ' . e($component['item_name'])
                    : 'Choose ' . e(max(1, (int) $component['choice_count'])) . ' from ' . e($component['category_name']) ?> ·
            <?php endforeach; ?>
            <?= e($combo['description'] ?? '') ?></p>
            <details><summary>Edit combo</summary>
                <form method="post" action="<?= e(url('/admin/promotions/combos/' . $combo['id'])) ?>" class="stack-small">
                    <?= csrf_field() ?><?php $comboFields($combo); ?>
                    <button class="btn btn--primary btn--small">Save combo</button>
                </form>
            </details>
            <?= $activeForm('/admin/promotions/combos/' . $combo['id'] . '/active', $combo) ?>
        </div>
        <div class="divider"></div>
    <?php endforeach; ?>
    <h3>Add combo</h3>
    <form method="post" action="<?= e(url('/admin/promotions/combos')) ?>" class="stack-small">
        <?= csrf_field() ?><?php $comboFields(null); ?>
        <button class="btn btn--primary">Add combo</button>
    </form>
</section>

<section class="card stack" id="promo-codes">
    <h2>Promo codes</h2>
    <?php if ($promos === []): ?><p class="muted">No promo codes yet.</p><?php endif; ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Code</th><th>Discount</th><th>Applies to</th><th>Window</th><th>Uses</th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($promos as $promo): ?>
            <tr>
                <td><strong><?= e($promo['code']) ?></strong></td>
                <td><?= $promo['kind'] === 'percent' ? e($promo['value']) . '% off' : e(money($promo['value'])) . ' off' ?>
                    <?= (int) $promo['minimum_order_paisa'] > 0 ? '<br><span class="muted">Min ' . e(money($promo['minimum_order_paisa'])) . '</span>' : '' ?></td>
                <td><?= e($promo['item_name'] ?? $promo['category_name'] ?? 'Whole order') ?></td>
                <td><?= $promo['starts_at'] ? e(\App\Core\Clock::format($promo['starts_at'])) : 'Now' ?> → <?= $promo['ends_at'] ? e(\App\Core\Clock::format($promo['ends_at'])) : 'No end' ?></td>
                <td><?= e($promo['use_count']) ?><?= $promo['total_use_limit'] !== null ? ' / ' . e($promo['total_use_limit']) : '' ?>
                    <br><span class="muted"><?= e(money($promo['discount_total'])) ?> given</span></td>
                <td><?= $activeBadge($promo) ?></td>
                <td>
                    <details><summary>Edit</summary>
                        <form method="post" action="<?= e(url('/admin/promotions/promos/' . $promo['id'])) ?>" class="stack-small">
                            <?= csrf_field() ?><?php $promoFields($promo); ?>
                            <button class="btn btn--primary btn--small">Save promo code</button>
                        </form>
                    </details>
                    <?= $activeForm('/admin/promotions/promos/' . $promo['id'] . '/active', $promo) ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <h3>Add promo code</h3>
    <form method="post" action="<?= e(url('/admin/promotions/promos')) ?>" class="stack-small">
        <?= csrf_field() ?><?php $promoFields(null); ?>
        <button class="btn btn--primary">Add promo code</button>
    </form>
</section>

<section class="card stack" id="happy-hours">
    <h2>Happy hours</h2>
    <?php if ($happyHours === []): ?><p class="muted">No happy hours yet.</p><?php endif; ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Name</th><th>Discount</th><th>Applies to</th><th>Days &amp; time</th><th>Status</th><th>Edit</th></tr></thead>
        <tbody>
        <?php foreach ($happyHours as $hour): ?>
            <tr>
                <td><strong><?= e($hour['name']) ?></strong></td>
                <td><?= e($hour['discount_pct']) ?>% off</td>
                <td><?= e($hour['item_name'] ?? $hour['category_name'] ?? '—') ?></td>
                <td><?= e(implode(', ', array_map(fn ($d) => $days[(int) $d] ?? $d, explode(',', (string) $hour['days'])))) ?>
                    <br><span class="muted"><?= e($hour['start_time']) ?>–<?= e($hour['end_time']) ?> cafe time</span></td>
                <td><?= $activeBadge($hour) ?></td>
                <td>
                    <details><summary>Edit</summary>
                        <form method="post" action="<?= e(url('/admin/promotions/happy-hours/' . $hour['id'])) ?>" class="stack-small">
                            <?= csrf_field() ?><?php $happyFields($hour); ?>
                            <button class="btn btn--primary btn--small">Save happy hour</button>
                        </form>
                    </details>
                    <?= $activeForm('/admin/promotions/happy-hours/' . $hour['id'] . '/active', $hour) ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <h3>Add happy hour</h3>
    <form method="post" action="<?= e(url('/admin/promotions/happy-hours')) ?>" class="stack-small">
        <?= csrf_field() ?><?php $happyFields(null); ?>
        <button class="btn btn--primary">Add happy hour</button>
    </form>
</section>

<section class="card stack" id="promo-report">
    <h2>Promo report</h2>
    <?php if ($report === []): ?><p class="muted">No promo codes to report on yet.</p>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Code</th><th>Kind</th><th>Value</th><th class="num">Uses</th><th class="num">Total discount given</th><th>Active</th></tr></thead>
        <tbody>
        <?php foreach ($report as $row): ?>
            <tr><td><strong><?= e($row['code']) ?></strong></td><td><?= e(ucfirst((string) $row['kind'])) ?></td>
            <td><?= $row['kind'] === 'percent' ? e($row['value']) . '%' : e(money($row['value'])) ?></td>
            <td class="num"><?= e($row['use_count']) ?></td><td class="num"><?= e(money($row['discount_total'])) ?></td>
            <td><?= (int) $row['is_active'] ? 'Yes' : 'No' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php endif; ?>
</section>
