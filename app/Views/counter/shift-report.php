<?php
/** Printable shift report. */
$shift = $shift ?? [];
$totals = $totals ?? [];
$takerName = $takerName ?? '';
?>
<div class="no-print row-between">
    <a class="btn btn--secondary" href="<?= e(url('/counter/shift')) ?>">← Shift</a>
    <button type="button" class="btn btn--primary" onclick="window.print()">Print report</button>
</div>
<article class="shift-report-print card stack" dir="ltr" lang="en">
    <header>
        <h1>Shift report #<?= e($shift['id']) ?></h1>
        <p><?= e($takerName) ?> · <?= status_badge($shift['status']) ?></p>
        <p>Opened <?= e(\App\Core\Clock::format($shift['opened_at'])) ?>
        <?php if (!empty($shift['closed_at'])): ?> · Closed <?= e(\App\Core\Clock::format($shift['closed_at'])) ?><?php endif; ?></p>
        <?php if (!empty($shift['note'])): ?><p>Note: <?= e($shift['note']) ?></p><?php endif; ?>
        <?php if (!empty($shift['force_reason'])): ?><p>Force-close reason: <?= e($shift['force_reason']) ?></p><?php endif; ?>
    </header>
    <?= partial('partials/shift-totals', ['shift' => $shift, 'totals' => $totals]) ?>
</article>
