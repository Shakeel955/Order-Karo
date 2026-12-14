<?php
/** Admin notifications: unpaid alerts, item reports, backup warnings. */
$notifications = $notifications ?? [];
$unreadOnly = $unreadOnly ?? false;
$types = $types ?? [];
$type = $type ?? '';
$typeLabel = fn (string $t) => ucfirst(str_replace('_', ' ', $t));
?>
<div class="page-head">
    <div><h1>Notifications</h1><p class="muted">Unpaid orders, kitchen item reports and backup warnings.</p></div>
    <div class="page-actions">
        <a class="btn btn--secondary" href="<?= e(url('/admin/notifications' . ($unreadOnly ? '' : '?unread=1'))) ?>"><?= $unreadOnly ? 'Show all' : 'Unread only' ?></a>
        <form method="post" action="<?= e(url('/admin/notifications/read-all')) ?>" class="inline-form">
            <?= csrf_field() ?><button class="btn btn--primary">Mark all as read</button>
        </form>
    </div>
</div>

<?php if ($notifications === []): ?>
    <div class="empty"><?= icon('bell') ?><p><?= $unreadOnly ? 'No unread notifications.' : 'No notifications yet.' ?></p></div>
<?php else: ?>
    <div class="stack">
        <?php foreach ($notifications as $notification): ?>
            <section class="card stack-small<?= $notification['is_read'] ? '' : ' is-unread' ?>">
                <div class="row-between">
                    <strong><?= icon($notification['is_read'] ? 'check-circle' : 'bell') ?> <?= e($notification['title']) ?></strong>
                    <span class="muted"><?= e(\App\Core\Clock::format($notification['created_at'])) ?></span>
                </div>
                <p><?= e($notification['body']) ?></p>
                <div class="row-between">
                    <span class="muted"><?= e(str_replace('_', ' ', $notification['type'])) ?>
                        <?php if ($notification['is_read']): ?>· Read by <?= e($notification['read_by_name'] ?? 'Admin') ?>, <?= e(\App\Core\Clock::format($notification['read_at'])) ?><?php endif; ?></span>
                    <span>
                        <?php if (!empty($notification['link'])): ?><a href="<?= e(url($notification['link'])) ?>">Open</a><?php endif; ?>
                        <?php if (!$notification['is_read']): ?>
                            <form method="post" action="<?= e(url('/admin/notifications/' . $notification['id'] . '/read')) ?>" class="inline-form">
                                <?= csrf_field() ?><button class="linklike">Mark as read</button>
                            </form>
                        <?php endif; ?>
                    </span>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
