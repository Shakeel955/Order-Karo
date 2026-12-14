<?php
/** CSV import: upload, preview with row reasons, result (P1-AUTH-04). */
$preview = $preview ?? null;
$result = $result ?? null;
$validCount = $validCount ?? 0;
?>
<div class="page-head"><h1>Import students</h1><a class="btn btn--ghost" href="<?= e(url('/admin/users')) ?>">Back to list</a></div>
<section class="card" style="max-width:760px">
    <p>Upload a CSV with columns <code>student ID, name, class</code> — one student per row. Duplicate student IDs are skipped. Every account starts with a temporary password and must set a new one at first sign-in.</p>
    <form method="post" action="<?= e(url($result === null && $preview === null ? '/admin/users/import/preview' : ($result === null ? '/admin/users/import' : '/admin/users/import/preview'))) ?>" enctype="multipart/form-data">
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
            <thead><tr><th scope="col">Student ID</th><th scope="col">Name</th><th scope="col">Class</th><th scope="col">Check</th></tr></thead>
            <tbody>
            <?php foreach ($preview as $row): ?>
                <tr>
                    <td class="num"><?= e($row['student_id']) ?></td>
                    <td><?= e($row['name']) ?></td>
                    <td><?= e($row['class']) ?></td>
                    <td><?php if ($row['valid']): ?><span class="badge badge--olive"><?= icon('check-circle') ?> OK</span><?php else: ?><span class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e($row['reason']) ?></span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <form method="post" action="<?= e(url('/admin/users/import')) ?>">
            <?= csrf_field() ?>
            <button class="btn btn--primary">Import <?= $validCount ?> student<?= $validCount === 1 ? '' : 's' ?></button>
        </form>
    <?php endif; ?>
    <?php if ($result !== null): ?>
        <h2 style="margin-top:var(--space-5)">Imported — <?= $result['created'] ?> created, <?= count($result['skipped']) ?> skipped</h2>
        <?php if (!empty($result['credentials'])): ?>
            <p><strong>Temporary passwords — shown once.</strong> Give each student theirs; a new password must be set at first sign-in.</p>
            <div class="table-wrap"><table class="table">
                <thead><tr><th scope="col">Student ID</th><th scope="col">Name</th><th scope="col">Temporary password</th></tr></thead>
                <tbody>
                <?php foreach ($result['credentials'] as $credential): ?>
                    <tr><td class="num"><?= e($credential['student_id']) ?></td><td><?= e($credential['name']) ?></td><td><code><?= e($credential['temporary_password']) ?></code></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
        <?php if ($result['skipped'] !== []): ?>
            <div class="table-wrap"><table class="table">
                <thead><tr><th scope="col">Student ID</th><th scope="col">Reason</th></tr></thead>
                <tbody>
                <?php foreach ($result['skipped'] as $row): ?>
                    <tr><td class="num"><?= e($row['student_id']) ?></td><td><span class="badge badge--terracotta"><?= icon('alert-circle') ?> <?= e($row['reason']) ?></span></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    <?php endif; ?>
</section>
