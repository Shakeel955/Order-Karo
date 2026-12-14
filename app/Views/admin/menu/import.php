<?php
/** Menu CSV import: preview with row reasons, then result. */
$preview = $preview ?? null;
$result = $result ?? null;
$validCount = $validCount ?? 0;
?>
<div class="page-head"><h1>Import menu items</h1><a class="btn btn--ghost" href="<?= e(url('/admin/menu')) ?>">Back to menu</a></div>
<section class="card" style="max-width:820px">
    <p>Upload a CSV with columns <code>name, category, price, source, description, shelf</code>. The category must exist; source is <code>kitchen</code> or <code>inventory</code>; shelf is <code>yes</code> for counter shelf items.</p>
    <form method="post" action="<?= e(url($result === null ? ($preview === null ? '/admin/menu/import/preview' : '/admin/menu/import') : '/admin/menu/import/preview')) ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <div class="field">
            <label for="csv">CSV file</label>
            <input type="file" id="csv" name="csv" accept=".csv,text/csv">
        </div>
        <button class="btn btn--primary">Check the file</button>
    </form>
    <?php if ($preview !== null): ?>
        <h2 style="margin-top:var(--space-5)">Preview — <?= $validCount ?> valid of <?= count($preview) ?> rows</h2>
        <div class="table-wrap"><table class="table">
            <thead><tr><th scope="col">Item</th><th scope="col">Category</th><th scope="col">Price</th><th scope="col">Source</th><th scope="col">Check</th></tr></thead>
            <tbody>
            <?php foreach ($preview as $row): ?>
                <tr>
                    <td><?= e($row['name']) ?></td><td><?= e($row['category']) ?></td><td class="num"><?= e($row['price']) ?></td><td><?= e($row['source']) ?></td>
                    <td><?php if ($row['valid']): ?><span class="badge badge--olive"><?= icon('check-circle') ?> OK</span><?php else: ?><span class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e($row['reason']) ?></span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <form method="post" action="<?= e(url('/admin/menu/import')) ?>">
            <?= csrf_field() ?>
            <button class="btn btn--primary">Import <?= $validCount ?> item<?= $validCount === 1 ? '' : 's' ?></button>
        </form>
    <?php endif; ?>
    <?php if ($result !== null): ?>
        <h2 style="margin-top:var(--space-5)">Imported — <?= $result['created'] ?> created, <?= count($result['skipped']) ?> skipped</h2>
        <?php foreach ($result['skipped'] as $row): ?>
            <p class="field-error"><?= icon('alert-circle') ?> <?= e($row['name']) ?>: <?= e($row['reason']) ?></p>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
