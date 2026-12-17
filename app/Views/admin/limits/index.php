<?php
/** Limits dashboard. */
$meters = $meters ?? [];
$jobs = $jobs ?? ['state' => 'never', 'age_seconds' => null];
$backup = $backup ?? null;
$age = fn (?int $s): string => $s === null ? 'never' : ($s < 3600 ? round($s / 60) . ' minutes ago' : ($s < 172800 ? round($s / 3600) . ' hours ago' : round($s / 86400) . ' days ago'));
$backupAge = $backup === null ? null : max(0, time() - (int) strtotime($backup['finished_at'] . ' UTC'));
?>
<div class="page-head"><div><h1>Limits and health</h1><p class="muted">Everything runs on free plans. This page shows how close each one is, so nothing stops by surprise.</p></div></div>

<section class="card stack">
    <h2>Free-plan usage</h2>
    <?php foreach ($meters as $m): $pct = $m['limit'] > 0 ? min(100, (int) round($m['used'] * 100 / $m['limit'])) : 0; ?>
        <div class="stack-small">
            <div class="row-between"><strong><?= e($m['name']) ?></strong><span><?= e($m['used']) ?> / <?= e($m['limit']) ?> <?= e($m['unit']) ?> · <?= e($pct) ?>%</span></div>
            <progress max="100" value="<?= e($pct) ?>" aria-label="<?= e($m['name']) ?>" style="width:100%"></progress>
            <?php if ($pct >= 80): ?><p class="banner banner--warning" role="status"><?= icon('alert-circle') ?><span>Above 80% of the free limit.</span></p><?php endif; ?>
            <p class="muted"><?= e($m['note']) ?></p>
        </div>
    <?php endforeach; ?>
</section>

<section class="card stack">
    <h2>Background jobs and backups</h2>
    <dl class="statement">
        <div class="row-between"><dt>Scheduled jobs</dt><dd><span class="badge <?= $jobs['state'] === 'ok' ? 'badge--olive' : 'badge--terracotta' ?>"><?= e($jobs['state']) ?></span> last success <?= e($age($jobs['age_seconds'])) ?></dd></div>
        <div class="row-between"><dt>Last good backup</dt><dd><span class="badge <?= $backup !== null && $backupAge < 2 * 86400 ? 'badge--olive' : 'badge--terracotta' ?>"><?= $backup === null ? 'none' : ($backupAge < 2 * 86400 ? 'ok' : 'old') ?></span> <?= e($age($backupAge)) ?></dd></div>
    </dl>
    <p class="muted">Backups are on the <a href="<?= e(url('/admin/backups')) ?>">Backups page</a>. The restore drill and recovery steps are in docs/RUNBOOK.md.</p>
</section>

<section class="card stack">
    <h2>Biggest tables</h2>
    <div class="table-wrap"><table class="table"><thead><tr><th scope="col">Table</th><th scope="col" class="num">Rows (approx.)</th></tr></thead><tbody>
        <?php foreach ($tables as $t): ?><tr><td><?= e($t['name']) ?></td><td class="num"><?= e(number_format((int) $t['row_count'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</section>
