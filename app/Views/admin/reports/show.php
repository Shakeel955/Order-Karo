<?php
/** One report table with export links for the same range. */
$report = $report ?? '';
$reportTitle = $reportTitle ?? 'Report';
$from = $from ?? '';
$to = $to ?? '';
$headers = $headers ?? [];
$rows = $rows ?? [];
$totals = $totals ?? null;
?>
<div class="page-head">
    <div><h1><?= e($reportTitle) ?></h1><p class="muted"><?= e($from) ?> to <?= e($to) ?></p></div>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/reports/' . $report . '/export?format=pdf&from=' . $from . '&to=' . $to)) ?>">PDF</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/reports/' . $report . '/export?format=xlsx&from=' . $from . '&to=' . $to)) ?>">Excel</a>
        <a class="btn btn--secondary" href="<?= e(url('/admin/reports/' . $report . '/export?format=csv&from=' . $from . '&to=' . $to)) ?>">CSV</a>
        <button class="btn btn--ghost" type="button" onclick="window.print()">Print</button>
        <a class="btn btn--ghost" href="<?= e(url('/admin/reports?from=' . $from . '&to=' . $to)) ?>">All reports</a>
    </div>
</div>

<form class="filter-form" method="get" action="<?= e(url('/admin/reports/' . $report)) ?>">
    <div class="field"><label for="rep-from">From</label><input type="date" id="rep-from" name="from" value="<?= e($from) ?>"></div>
    <div class="field"><label for="rep-to">To</label><input type="date" id="rep-to" name="to" value="<?= e($to) ?>"></div>
    <button class="btn btn--primary btn--small">Show range</button>
</form>

<section class="card">
    <?php if ($rows === []): ?><div class="empty"><p>No data for this range.</p></div>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><?php foreach ($headers as $header): ?><th><?= e($header) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <tr><?php foreach ($row as $cell): ?><td><?= e($cell) ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
        </tbody>
        <?php if ($totals !== null): ?>
        <tfoot><tr><?php foreach ($totals as $cell): ?><th><?= e($cell) ?></th><?php endforeach; ?></tr></tfoot>
        <?php endif; ?>
    </table></div>
    <?php endif; ?>
</section>
