<?php
/** Printable QR sheet: one code per table, deactivated tables marked (P2-QR-01). */
$tables = $tables ?? [];
?>
<div class="page-head">
    <div><h1>Table QR sheet</h1><p class="muted">Print and cut out one code per table. Each code opens that table’s ordering link.</p></div>
    <div class="page-actions">
        <button class="btn btn--primary" type="button" onclick="window.print()">Print QR sheet</button>
        <a class="btn btn--ghost" href="<?= e(url('/admin/tables')) ?>">Tables</a>
    </div>
</div>

<?php if ($tables === []): ?>
    <div class="empty"><p>No tables yet. Add tables first, then print their QR codes.</p></div>
<?php else: ?>
<div class="stat-grid">
    <?php foreach ($tables as $table): ?>
        <section class="card stack-small" id="table-<?= (int) $table['id'] ?>" style="text-align:center">
            <h2>Table <?= e($table['number']) ?></h2>
            <?php if (!empty($table['area_name'])): ?><p class="muted"><?= e($table['area_name']) ?></p><?php endif; ?>
            <?= \App\Services\QrCode::svg(url('/t/' . $table['number'])) ?>
            <p><a href="<?= e(url('/t/' . rawurlencode((string) $table['number']))) ?>"><?= e(url('/t/' . $table['number'])) ?></a></p>
            <?php if ((int) $table['is_active']): ?>
                <p><span class="badge badge--olive"><?= icon('check-circle') ?> Active — scan to order</span></p>
            <?php else: ?>
                <p><span class="badge badge--terracotta"><?= icon('alert-circle') ?> Deactivated — do not display</span></p>
                <p class="muted">Scanning shows a clear “table unavailable” message until it is reactivated.</p>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>
<?php endif; ?>
