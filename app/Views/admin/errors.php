<?php
/** Errors and scheduler status. */
$errors = $errors ?? [];
$jobStatus = $jobStatus ?? ['state' => 'never', 'age_seconds' => null, 'last' => null];
$jobHistory = $jobHistory ?? [];
?>
<div class="page-head">
    <div><h1>Errors and jobs</h1><p class="muted">Recent errors are kept here (newest 2,000, 30 days) because the hosting has no log files.</p></div>
    <div class="page-actions">
        <form method="post" action="<?= e(url('/admin/errors/run-jobs')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn--primary">Run jobs now</button></form>
        <?php if ($errors !== []): ?>
            <form method="post" action="<?= e(url('/admin/errors/clear')) ?>" class="inline-form" data-confirm="Clear the whole error log?"><?= csrf_field() ?><button class="btn btn--ghost">Clear log</button></form>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <h2>Scheduler</h2>
    <?php if ($jobStatus['state'] === 'ok'): ?>
        <p class="chip chip--olive"><?= icon('check-circle') ?> Jobs ran <?= e((string) round(($jobStatus['age_seconds'] ?? 0) / 60)) ?> min ago.</p>
    <?php elseif ($jobStatus['state'] === 'stale'): ?>
        <p class="banner banner--call" role="alert"><?= icon('alert-circle') ?> <span>Jobs have not run for <?= e((string) round(($jobStatus['age_seconds'] ?? 0) / 60)) ?> minutes. Check the GitHub Actions schedule.</span></p>
    <?php else: ?>
        <p class="muted">Jobs have never run.<?= empty($schedulerConfigured) ? ' Set JOB_TOKEN to turn the scheduler door on.' : '' ?></p>
    <?php endif; ?>
    <?php if ($jobHistory !== []): ?>
        <table class="table"><thead><tr><th>Started (UTC)</th><th>Trigger</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($jobHistory as $r): ?>
            <tr><td><?= e((string) $r['started_at']) ?></td><td><?= e((string) $r['trigger_type']) ?></td><td><?= e((string) $r['status']) ?></td></tr>
        <?php endforeach; ?></tbody></table>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Errors (<?= e((string) ($total ?? 0)) ?>)</h2>
    <?php if ($errors === []): ?>
        <p class="chip chip--olive"><?= icon('check-circle') ?> No errors recorded.</p>
    <?php else: ?>
        <table class="table"><thead><tr><th>Time (UTC)</th><th>Message</th><th>Where</th></tr></thead><tbody>
        <?php foreach ($errors as $row): ?>
            <tr>
                <td><?= e((string) $row['created_at']) ?></td>
                <td><?= e((string) $row['message']) ?>
                    <?php if (!empty($row['context'])): ?><details><summary>Details</summary><pre><?= e((string) $row['context']) ?></pre></details><?php endif; ?></td>
                <td><?= e((string) ($row['url'] ?? '')) ?></td>
            </tr>
        <?php endforeach; ?></tbody></table>
    <?php endif; ?>
</div>
