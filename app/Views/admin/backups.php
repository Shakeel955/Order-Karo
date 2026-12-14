<?php
/** Backups: run one now, history, last success, stale warning. Restore is CLI-only. */
$history = $history ?? [];
$lastSuccess = $lastSuccess ?? null;
$stale = $stale ?? true;
$backupDir = $backupDir ?? '';
$offsiteDir = $offsiteDir ?? '';
?>
<div class="page-head">
    <div><h1>Backups</h1><p class="muted">Daily backups, kept away from the main server. Restore is done from the command line only, so it can never happen by accident.</p></div>
    <div class="page-actions">
        <form method="post" action="<?= e(url('/admin/backups/run')) ?>" class="inline-form">
            <?= csrf_field() ?><button class="btn btn--primary">Run backup now</button>
        </form>
    </div>
</div>

<?php if ($stale): ?>
    <div class="banner banner--call" role="alert"><?= icon('alert-circle') ?>
        <span><?= $lastSuccess === null ? 'No backup has ever succeeded.' : 'No successful backup in the last 26 hours.' ?> Run one now and check the schedule.</span>
    </div>
<?php else: ?>
    <p class="chip chip--olive"><?= icon('check-circle') ?> Last successful backup <?= e(\App\Core\Clock::format($lastSuccess['finished_at'])) ?> · <?= e($lastSuccess['file_name']) ?></p>
<?php endif; ?>

<section class="card stack-small">
    <p>Backup folder: <code><?= e($backupDir) ?></code></p>
    <p>Off-site copy: <?= $offsiteDir !== '' ? '<code>' . e($offsiteDir) . '</code>' : '<span class="muted">Not set — add BACKUP_OFFSITE_DIR to .env so a copy leaves this machine.</span>' ?></p>
    <p class="muted">Schedule <code>scripts/backup.cmd</code> daily (Windows Task Scheduler) or <code>php scripts/backup.php</code> (cron).
    To restore: <code>php scripts/restore.php &lt;backup-file.sql&gt;</code> — it asks for confirmation first.</p>
</section>

<?php if ($history === []): ?>
    <div class="empty"><p>No backups have run yet.</p></div>
<?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Started</th><th>Status</th><th>File</th><th class="num">Size</th><th>Trigger</th><th>Message</th></tr></thead>
        <tbody>
        <?php foreach ($history as $backup): ?>
            <tr>
                <td><?= e(\App\Core\Clock::format($backup['started_at'])) ?></td>
                <td><?= status_badge($backup['status']) ?></td>
                <td><?= e($backup['file_name'] ?? '—') ?><?php if (!empty($backup['offsite_location'])): ?><br><span class="muted">Off-site copy saved</span><?php endif; ?></td>
                <td class="num"><?= $backup['file_size'] !== null ? e(number_format((int) $backup['file_size'] / 1024, 1)) . ' KB' : '—' ?></td>
                <td><?= e(ucfirst($backup['trigger_type'])) ?></td>
                <td><?= e($backup['message'] ?? '') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>
