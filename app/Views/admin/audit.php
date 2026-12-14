<?php
/** Audit log: add-only, filter by user/date/action/record, paged. Secrets never stored. */
$entries = $entries ?? [];
$filters = $filters ?? [];
$page = $page ?? 1;
$pages = $pages ?? 1;
$total = $total ?? 0;
$actions = $actions ?? [];
$recordTypes = $recordTypes ?? [];
$query = array_filter($filters);
$pretty = function (?string $json): string {
    if ($json === null || $json === '') return '—';
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) return $json;
    $parts = [];
    foreach ($decoded as $key => $value) {
        if (preg_match('/password|otp|token|secret|pin/i', (string) $key)) continue;
        $parts[] = $key . ': ' . (is_array($value) ? json_encode($value) : (string) $value);
    }
    return $parts === [] ? '—' : implode(' · ', $parts);
};
?>
<div class="page-head">
    <div><h1>Audit and security</h1><p class="muted">Add-only. No screen can edit or delete these entries. <?= e($total) ?> matching.</p></div>
</div>

<form class="filter-form" method="get" action="<?= e(url('/admin/audit')) ?>">
    <div class="field"><label for="a-user">User</label>
        <input id="a-user" name="user" value="<?= e($filters['user'] ?? '') ?>" placeholder="Name or user ID"></div>
    <div class="field"><label for="a-from">From</label>
        <input id="a-from" type="date" name="from" value="<?= e($filters['from'] ?? '') ?>"></div>
    <div class="field"><label for="a-to">To</label>
        <input id="a-to" type="date" name="to" value="<?= e($filters['to'] ?? '') ?>"></div>
    <div class="field"><label for="a-action">Action</label>
        <select id="a-action" name="action"><option value="">All actions</option>
            <?php foreach ($actions as $action): ?><option value="<?= e($action) ?>" <?= selected(($filters['action'] ?? '') === $action) ?>><?= e($action) ?></option><?php endforeach; ?>
        </select></div>
    <div class="field"><label for="a-type">Record type</label>
        <select id="a-type" name="record_type"><option value="">All records</option>
            <?php foreach ($recordTypes as $type): ?><option value="<?= e($type) ?>" <?= selected(($filters['record_type'] ?? '') === $type) ?>><?= e($type) ?></option><?php endforeach; ?>
        </select></div>
    <div class="field"><label for="a-id">Record ID</label>
        <input id="a-id" name="record_id" value="<?= e($filters['record_id'] ?? '') ?>"></div>
    <button class="btn btn--primary btn--small">Apply filters</button>
    <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/audit')) ?>">Clear</a>
</form>

<?php if ($entries === []): ?>
    <div class="empty"><p>No audit entries match these filters.</p></div>
<?php else: ?>
    <div class="table-wrap"><table class="table">
        <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Record</th><th>Old → new</th></tr></thead>
        <tbody>
        <?php foreach ($entries as $entry): ?>
            <tr>
                <td><?= e(\App\Core\Clock::format($entry['created_at'])) ?></td>
                <td><?= e($entry['actor_name'] ?? 'System') ?><?php if (!empty($entry['actor_role'])): ?><br><span class="muted"><?= e($entry['actor_role']) ?></span><?php endif; ?></td>
                <td><code><?= e($entry['action']) ?></code></td>
                <td><?= e($entry['record_type'] ?? '—') ?><?php if (!empty($entry['record_id'])): ?> #<?= e($entry['record_id']) ?><?php endif; ?></td>
                <td><span class="audit-old"><?= e($pretty($entry['old_value'])) ?></span> → <?= e($pretty($entry['new_value'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
<?php endif; ?>

<?php if ($pages > 1): ?>
    <nav class="pager" aria-label="Audit pages">
        <?php if ($page > 1): ?><a href="<?= e(url('/admin/audit?' . http_build_query($query + ['page' => $page - 1]))) ?>">← Newer</a><?php endif; ?>
        <span>Page <?= e($page) ?> of <?= e($pages) ?></span>
        <?php if ($page < $pages): ?><a href="<?= e(url('/admin/audit?' . http_build_query($query + ['page' => $page + 1]))) ?>">Older →</a><?php endif; ?>
    </nav>
<?php endif; ?>
