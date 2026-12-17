<?php
/** Email campaigns by customer group. */
$counts = $counts ?? [];
$history = $history ?? [];
?>
<div class="page-head"><div><h1>Campaigns</h1>
    <p class="muted">Emails go only to customers who chose to receive offers. You can send <?= e($remaining) ?> more today (a daily limit keeps the free email plan free).</p></div></div>

<section class="card stack">
    <h2>Customer groups</h2>
    <ul class="plain-list">
        <?php foreach (\App\Services\CampaignService::SEGMENTS as $key => $label): ?>
            <li class="row-between"><span><?= e($label) ?></span><strong><?= e($counts[$key] ?? 0) ?></strong></li>
        <?php endforeach; ?>
    </ul>
</section>

<section class="card stack">
    <h2>Send a campaign</h2>
    <form method="post" action="<?= e(url('/admin/campaigns/send')) ?>" class="form-grid" data-confirm="Send this email now? It cannot be undone.">
        <?= csrf_field() ?>
        <div class="field"><label for="segment">Send to</label>
            <select id="segment" name="segment"><?php foreach (\App\Services\CampaignService::SEGMENTS as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?> (<?= e($counts[$key] ?? 0) ?>)</option><?php endforeach; ?></select></div>
        <div class="field"><label for="subject">Subject</label><input id="subject" name="subject" maxlength="150" required></div>
        <div class="field"><label for="body">Message</label><textarea id="body" name="body" rows="6" maxlength="3000" required></textarea></div>
        <button class="btn btn--primary">Send campaign</button>
    </form>
</section>

<section class="card stack">
    <h2>Sent campaigns</h2>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>Date</th><th>Group</th><th>Subject</th><th class="num">Sent</th><th class="num">Failed</th></tr></thead>
        <tbody>
        <?php foreach ($history as $c): ?>
            <tr><td><?= e(\App\Core\Clock::format($c['created_at'])) ?></td><td><?= e($c['segment']) ?></td><td><?= e($c['subject']) ?></td><td class="num"><?= e($c['sent_count']) ?></td><td class="num"><?= e($c['failed_count']) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($history === []): ?><tr><td colspan="5" class="muted">No campaigns sent yet.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
