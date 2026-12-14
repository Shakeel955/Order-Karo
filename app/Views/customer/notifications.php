<?php
/** Customer notifications with mark-read actions. */
$notifications = $notifications ?? [];
$unreadCount = (int) ($unreadCount ?? 0);
?>
<?php if ($unreadCount > 0): ?>
    <form method="post" action="<?= e(url('/notifications/read-all')) ?>" class="stack">
        <?= csrf_field() ?>
        <button class="btn btn--secondary btn--block"><?= e(__('Mark all as read')) ?> (<?= e($unreadCount) ?>)</button>
    </form>
<?php endif; ?>
<?php if ($notifications === []): ?>
    <div class="empty"><?= icon('bell') ?><p><?= e(__('No notifications yet. Order updates will appear here.')) ?></p></div>
<?php else: ?>
    <div class="stack">
        <?php foreach ($notifications as $notification): ?>
            <?php $unread = (int) ($notification['is_read'] ?? 0) === 0; ?>
            <section class="card stack-small notification-card<?= $unread ? ' is-unread' : '' ?>">
                <div class="row-between">
                    <strong><?= e($notification['title']) ?></strong>
                    <?php if ($unread): ?><span class="badge badge--amber"><?= e(__('Unread')) ?></span><?php endif; ?>
                </div>
                <p><?= e($notification['body']) ?></p>
                <p class="muted"><?= e(\App\Core\Clock::format($notification['created_at'])) ?> · <?= e(ago($notification['created_at'])) ?></p>
                <div class="row-between">
                    <?php if (!empty($notification['link'])): ?>
                        <a class="btn btn--primary btn--small" href="<?= e(url($notification['link'])) ?>"><?= e(__('Open')) ?></a>
                    <?php else: ?><span></span><?php endif; ?>
                    <?php if ($unread): ?>
                        <form method="post" action="<?= e(url('/notifications/' . $notification['id'] . '/read')) ?>" class="inline-form">
                            <?= csrf_field() ?><button class="btn btn--ghost btn--small"><?= e(__('Mark as read')) ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
