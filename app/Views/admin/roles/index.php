<?php
/** Custom roles: tick the features each role may use. */
$roles = $roles ?? [];
$bases = ['admin' => 'Admin', 'order_taker' => 'Order Taker', 'kitchen_staff' => 'Kitchen Staff'];
$grid = function (string $base, array $granted, string $idp): void {
    foreach (\App\Services\PermissionService::featuresFor($base) as $key => $f): ?>
        <label class="checkbox"><input type="checkbox" name="features[]" value="<?= e($key) ?>" <?= in_array($key, $granted, true) ? 'checked' : '' ?>> <?= e($f[0]) ?></label>
    <?php endforeach;
};
?>
<div class="page-head"><div><h1>Custom roles</h1>
    <p class="muted">A custom role is a built-in role with some features switched off, for example a Manager who is an Admin without Users and Settings. Assign it on the user's edit page. People without a custom role keep the full built-in role.</p></div></div>

<section class="card stack">
    <h2>New role</h2>
    <p class="muted">Create the role, then tick the features it may use (save to see the list for the chosen base role).</p>
    <?php foreach ($bases as $base => $label): ?>
        <details>
            <summary>Based on <?= e($label) ?></summary>
            <form method="post" action="<?= e(url('/admin/roles')) ?>" class="form-grid">
                <?= csrf_field() ?><input type="hidden" name="base_role" value="<?= e($base) ?>">
                <div class="field"><label for="n-<?= e($base) ?>">Role name</label><input id="n-<?= e($base) ?>" name="name" maxlength="60" required></div>
                <fieldset class="option-group"><legend>Allowed features</legend><?php $grid($base, array_keys(\App\Services\PermissionService::featuresFor($base)), 'n'); ?></fieldset>
                <button class="btn btn--primary">Create role</button>
            </form>
        </details>
    <?php endforeach; ?>
</section>

<?php foreach ($roles as $r): $granted = \App\Services\PermissionService::granted($r); ?>
<section class="card stack">
    <h2><?= e($r['name']) ?> <span class="muted">· based on <?= e($bases[$r['base_role']] ?? $r['base_role']) ?></span></h2>
    <form method="post" action="<?= e(url('/admin/roles/' . $r['id'])) ?>" class="form-grid">
        <?= csrf_field() ?><input type="hidden" name="base_role" value="<?= e($r['base_role']) ?>">
        <div class="field"><label for="r-<?= e($r['id']) ?>">Role name</label><input id="r-<?= e($r['id']) ?>" name="name" maxlength="60" value="<?= e($r['name']) ?>" required></div>
        <fieldset class="option-group"><legend>Allowed features</legend><?php $grid($r['base_role'], $granted, 'r'); ?></fieldset>
        <button class="btn btn--primary">Save</button>
    </form>
    <form method="post" action="<?= e(url('/admin/roles/' . $r['id'] . '/delete')) ?>" data-confirm="Delete this role? People who have it get the full built-in role again.">
        <?= csrf_field() ?><button class="btn btn--ghost">Delete role</button>
    </form>
</section>
<?php endforeach; ?>
