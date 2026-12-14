<?php
/** Report index with a shared date range (P3-RPT). */
$reports = $reports ?? [];
$from = $from ?? \App\Core\Clock::today();
$to = $to ?? $from;
$range = '?from=' . $from . '&to=' . $to;
?>
<div class="page-head">
    <div><h1>Reports</h1><p class="muted">Totals tie to payments. Pick a range, then open or export a report.</p></div>
    <div class="page-actions"><a class="btn btn--secondary" href="<?= e(url('/admin/reports/schedules')) ?>">Scheduled reports</a></div>
</div>

<form class="filter-form" method="get" action="<?= e(url('/admin/reports')) ?>">
    <div class="field"><label for="rep-from">From</label><input type="date" id="rep-from" name="from" value="<?= e($from) ?>"></div>
    <div class="field"><label for="rep-to">To</label><input type="date" id="rep-to" name="to" value="<?= e($to) ?>"></div>
    <button class="btn btn--primary btn--small">Set range</button>
</form>

<div class="stat-grid">
    <?php foreach ($reports as $key => $title): ?>
        <div class="stat-card">
            <span class="stat-label"><?= e($title) ?></span>
            <span class="stat-note"><?= e($from) ?> to <?= e($to) ?></span>
            <span>
                <a class="btn btn--primary btn--small" href="<?= e(url('/admin/reports/' . $key . $range)) ?>">Open</a>
                <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/reports/' . $key . '/export?format=pdf&from=' . $from . '&to=' . $to)) ?>">PDF</a>
                <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/reports/' . $key . '/export?format=xlsx&from=' . $from . '&to=' . $to)) ?>">Excel</a>
                <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/reports/' . $key . '/export?format=csv&from=' . $from . '&to=' . $to)) ?>">CSV</a>
            </span>
        </div>
    <?php endforeach; ?>
</div>
