<?php
/** Admin messages: search everything (read-only), send to a screen, presence. */
$filters = $filters ?? [];
$messages = $messages ?? [];
$handovers = $handovers ?? [];
$reports = $reports ?? [];
$notes = $notes ?? [];
$presence = $presence ?? [];
?>
<div class="page-head">
    <div><h1>Messages</h1><p class="muted">Messages and notes cannot be edited or deleted after sending.</p></div>
</div>

<div class="admin-panels with-side">
    <div class="stack">
        <form class="filter-form" method="get" action="<?= e(url('/admin/messages')) ?>">
            <div class="field"><label for="m-author">Author</label>
                <input id="m-author" name="author" value="<?= e($filters['author'] ?? '') ?>"></div>
            <div class="field"><label for="m-date">Date</label>
                <input id="m-date" type="date" name="date" value="<?= e($filters['date'] ?? '') ?>"></div>
            <div class="field"><label for="m-order">Order number</label>
                <input id="m-order" name="order" value="<?= e($filters['order'] ?? '') ?>" placeholder="A-042"></div>
            <button class="btn btn--primary btn--small">Search</button>
            <a class="btn btn--ghost btn--small" href="<?= e(url('/admin/messages')) ?>">Clear</a>
        </form>

        <section class="card stack-small">
            <h2>Staff messages</h2>
            <?php if ($messages === []): ?><p class="muted">No messages match.</p><?php endif; ?>
            <?php foreach ($messages as $message): ?>
                <p><strong><?= e($message['sender_name']) ?></strong> → <?= e(ucfirst($message['to_screen'])) ?>:
                <?= e($message['body']) ?>
                <span class="muted">· <?= e(\App\Core\Clock::format($message['created_at'])) ?>
                <?= $message['read_at'] ? '· Read by ' . e($message['read_by_name']) . ' ' . e(\App\Core\Clock::time($message['read_at'])) : '· Unread' ?></span></p>
            <?php endforeach; ?>
        </section>

        <section class="card stack-small">
            <h2>Internal order notes</h2>
            <?php if ($notes === []): ?><p class="muted">No notes match.</p><?php endif; ?>
            <?php foreach ($notes as $note): ?>
                <p><a href="<?= e(url('/admin/orders/' . $note['order_public_id'])) ?>">Order <?= e($note['number']) ?></a> —
                <strong><?= e($note['author_name']) ?></strong>: <?= e($note['note']) ?>
                <span class="muted">· <?= e(\App\Core\Clock::format($note['created_at'])) ?></span></p>
            <?php endforeach; ?>
        </section>

        <section class="card stack-small">
            <h2>Handover notes</h2>
            <?php if ($handovers === []): ?><p class="muted">No handover notes match.</p><?php endif; ?>
            <?php foreach ($handovers as $note): ?>
                <p><strong><?= e($note['author_name']) ?></strong> for <?= e(str_replace('_', ' ', $note['audience'])) ?>:
                <?= e($note['body']) ?> <span class="muted">· <?= e(\App\Core\Clock::format($note['created_at'])) ?></span></p>
            <?php endforeach; ?>
        </section>

        <section class="card stack-small">
            <h2>Item reports</h2>
            <?php if ($reports === []): ?><p class="muted">No item reports match.</p><?php endif; ?>
            <?php foreach ($reports as $report): ?>
                <p><strong><?= e($report['item_name']) ?></strong>: <?= e($report['reason']) ?>
                <span class="muted">· <?= e($report['reported_by_name']) ?>, <?= e(\App\Core\Clock::format($report['created_at'])) ?></span></p>
            <?php endforeach; ?>
        </section>
    </div>

    <aside class="stack">
        <section class="card stack">
            <h2>Send a message</h2>
            <form method="post" action="<?= e(url('/admin/messages')) ?>" class="stack-small">
                <?= csrf_field() ?>
                <div class="field"><label for="send-screen">To</label>
                    <select id="send-screen" name="to_screen">
                        <option value="kitchen">Kitchen board</option>
                        <option value="counter">Counter</option>
                    </select></div>
                <div class="field"><label for="send-body">Message</label>
                    <input id="send-body" name="body" maxlength="200" required placeholder="Up to 200 characters"></div>
                <button class="btn btn--primary btn--block">Send message</button>
            </form>
            <div class="divider"></div>
            <h2>Handover note</h2>
            <form method="post" action="<?= e(url('/admin/handover')) ?>" class="stack-small">
                <?= csrf_field() ?>
                <div class="field"><label for="handover-audience">For</label>
                    <select id="handover-audience" name="audience">
                        <option value="all_staff">All staff</option>
                        <option value="counter">Counter</option>
                        <option value="kitchen">Kitchen</option>
                    </select></div>
                <div class="field"><label for="handover-body">Note</label>
                    <textarea id="handover-body" name="body" maxlength="500" rows="3" required></textarea></div>
                <button class="btn btn--secondary btn--block">Save handover note</button>
            </form>
        </section>

        <section class="card stack-small">
            <h2>Who is on which screen</h2>
            <?php if ($presence === []): ?><p class="muted">No staff signed in right now.</p><?php endif; ?>
            <?php foreach ($presence as $person): ?>
                <div class="row-between">
                    <span><strong><?= e($person['full_name']) ?></strong><br><span class="muted"><?= e(str_replace('_', ' ', $person['role'])) ?></span></span>
                    <span><?= e(ucfirst((string) ($person['screen'] ?? '—'))) ?><br><span class="muted"><?= e(ago($person['last_activity_at'])) ?></span></span>
                </div>
            <?php endforeach; ?>
        </section>
    </aside>
</div>
