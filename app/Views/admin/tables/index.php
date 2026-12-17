<?php
/** Tables admin: list, areas, add/rename/deactivate/delete (TBL-01 to 04). */
$tables = $tables ?? [];
$areas = $areas ?? [];
?>
<div class="page-head"><div><h1>Tables</h1><p class="muted">Each table has a QR code linking to its ordering page.</p></div>
    <div class="page-actions"><a class="btn btn--primary" href="<?= e(url('/admin/tables/qr-sheet')) ?>">Printable QR sheet</a></div></div>

<div class="admin-panels with-side">
    <div>
        <section class="card">
            <h2>Areas</h2>
            <p class="field-hint">Areas are optional; customers and the counter can filter by area (TBL-04).</p>
            <div class="table-wrap"><table class="table">
                <thead class="visually-hidden"><tr><th scope="col">Area</th><th scope="col">Tables</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($areas as $area): ?>
                    <tr>
                        <td><strong><?= e($area['name']) ?></strong></td>
                        <td class="num"><?= (int) $area['table_count'] ?> tables</td>
                        <td>
                            <form class="inline-form" method="post" action="<?= e(url('/admin/tables/areas/' . $area['id'])) ?>"><?= csrf_field() ?><input type="text" name="name" value="<?= e($area['name']) ?>" style="width:130px" aria-label="Area name"> <button class="btn btn--ghost btn--small">Rename</button></form> ·
                            <form class="inline-form" method="post" action="<?= e(url('/admin/tables/areas/' . $area['id'] . '/delete')) ?>" data-confirm="Delete this area? Only possible when no table uses it."><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <form method="post" action="<?= e(url('/admin/tables/areas')) ?>" class="form-grid grid-2" style="align-items:end">
                <?= csrf_field() ?>
                <div class="field"><label for="area-name">Add area</label><input type="text" id="area-name" name="name" placeholder="e.g. Indoor"></div>
                <div><button class="btn btn--secondary">Add area</button></div>
            </form>
        </section>

        <section class="card">
            <h2>Tables</h2>
            <div class="table-wrap"><table class="table">
                <thead><tr><th scope="col">Number</th><th scope="col">Area</th><th scope="col">Status</th><th scope="col">QR code</th><th scope="col">Table link</th><th scope="col">Actions</th></tr></thead>
                <tbody>
                <?php foreach ($tables as $table): ?>
                    <tr>
                        <td><strong><?= e($table['number']) ?></strong></td>
                        <td><?= e($table['area_name'] ?? '—') ?></td>
                        <td><?= (int) $table['is_active'] ? '<span class="badge badge--olive">Active</span>' : '<span class="badge badge--terracotta">Deactivated</span>' ?></td>
                        <td>
                            <a href="<?= e(url('/admin/tables/qr-sheet#table-' . $table['id'])) ?>" aria-label="QR code for table <?= e($table['number']) ?>">
                                <?= \App\Services\QrCode::svg(url('/t/' . $table['number']), 96) ?>
                            </a>
                            <br><span class="muted">Table <?= e($table['number']) ?><?= (int) $table['is_active'] ? '' : ' · deactivated' ?></span>
                        </td>
                        <td><a href="<?= e(url('/t/' . rawurlencode($table['number']))) ?>"><?= e(url('/t/' . $table['number'])) ?></a>
                            <br><a href="<?= e(url('/admin/tables/qr-sheet#table-' . $table['id'])) ?>">Print QR</a></td>
                        <td>
                            <form class="inline-form" method="post" action="<?= e(url('/admin/tables/' . $table['id'])) ?>"><?= csrf_field() ?>
                                <input type="text" name="number" value="<?= e($table['number']) ?>" style="width:110px" aria-label="Table number">
                                <select name="area_id" style="width:110px" aria-label="Area"><option value="">No area</option>
                                    <?php foreach ($areas as $area): ?><option value="<?= (int) $area['id'] ?>" <?= selected((string) ($table['area_id'] ?? '') === (string) $area['id']) ?>><?= e($area['name']) ?></option><?php endforeach; ?>
                                </select>
                                <button class="btn btn--ghost btn--small">Save</button>
                            </form> ·
                            <?php if ((int) $table['is_active']): ?>
                                <form class="inline-form" method="post" action="<?= e(url('/admin/tables/' . $table['id'] . '/deactivate')) ?>"><?= csrf_field() ?><button class="linklike">Deactivate</button></form> ·
                            <?php else: ?>
                                <form class="inline-form" method="post" action="<?= e(url('/admin/tables/' . $table['id'] . '/reactivate')) ?>"><?= csrf_field() ?><button class="linklike">Reactivate</button></form> ·
                            <?php endif; ?>
                            <form class="inline-form" method="post" action="<?= e(url('/admin/tables/' . $table['id'] . '/delete')) ?>" data-confirm="Delete this table? Only possible when no order was ever placed at it."><?= csrf_field() ?><button class="linklike linklike--danger">Delete</button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
    </div>
    <section class="card side-panel">
        <h2>Add table</h2>
        <form method="post" action="<?= e(url('/admin/tables')) ?>">
            <?= csrf_field() ?>
            <div class="field">
                <label for="t-number">Table number * <span class="muted">(free text, e.g. A3, Lawn-2)</span></label>
                <input type="text" id="t-number" name="number" required>
                <?= error('number') ?>
            </div>
            <div class="field">
                <label for="t-area">Area</label>
                <select id="t-area" name="area_id"><option value="">No area</option>
                    <?php foreach ($areas as $area): ?><option value="<?= (int) $area['id'] ?>"><?= e($area['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <button class="btn btn--primary">Add table</button>
        </form>
    </section>
</div>
