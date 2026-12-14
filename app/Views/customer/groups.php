<?php
/** Group orders: start, join with a code, my groups. */
$groups = $groups ?? [];
$tables = $tables ?? [];
?>
<section class="card stack">
    <h2><?= e(__('Start a group order')) ?></h2>
    <p class="muted"><?= e(__('Friends join with a code, add their own items and pay their own share from their wallet.')) ?></p>
    <form method="post" action="<?= e(url('/groups')) ?>" class="stack">
        <?= csrf_field() ?>
        <div class="field">
            <label for="group-table"><?= e(__('Table')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
            <select id="group-table" name="table_number">
                <option value=""><?= e(__('Counter collection')) ?></option>
                <?php foreach ($tables as $table): ?>
                    <option value="<?= e($table['number']) ?>"><?= e(__('Table')) ?> <?= e($table['number']) ?><?= $table['area_name'] ? ' · ' . e($table['area_name']) : '' ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Start group')) ?></button>
    </form>
</section>

<section class="card stack">
    <h2><?= e(__('Join with a code')) ?></h2>
    <form method="post" action="<?= e(url('/groups/join')) ?>" class="stack">
        <?= csrf_field() ?>
        <div class="field">
            <label for="join-code"><?= e(__('Join code')) ?></label>
            <input id="join-code" name="join_code" required maxlength="12" autocomplete="off"
                   placeholder="ABC123" style="text-transform:uppercase">
        </div>
        <button class="btn btn--secondary btn--block"><?= e(__('Join group')) ?></button>
    </form>
</section>

<section class="stack">
    <h2 class="section-title"><?= e(__('My groups')) ?></h2>
    <?php if ($groups === []): ?>
        <div class="empty"><p><?= e(__('No group orders yet.')) ?></p></div>
    <?php endif; ?>
    <?php foreach ($groups as $group): ?>
        <a class="card order-card" href="<?= e(url('/groups/' . $group['public_id'])) ?>">
            <div class="row-between">
                <strong><?= e(__('Join code')) ?>: <?= e($group['join_code']) ?></strong>
                <?= status_badge($group['status']) ?>
            </div>
            <p class="muted">
                <?= e(__('Host')) ?>: <?= e($group['host_name']) ?> ·
                <?= e($group['member_count']) ?> <?= e(__('members')) ?> ·
                <?= $group['table_number'] ? e(__('Table')) . ' ' . e($group['table_number']) : e(__('Counter')) ?> ·
                <?= e(\App\Core\Clock::format($group['created_at'])) ?>
            </p>
        </a>
    <?php endforeach; ?>
</section>
