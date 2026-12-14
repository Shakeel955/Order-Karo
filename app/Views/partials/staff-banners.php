<?php
/**
 * Unread staff messages and handover notes as banners (COM-02/05).
 * Expects: $messages, $handover, $acknowledgePath.
 */
$messages = $messages ?? [];
$handover = $handover ?? [];
$acknowledgePath = $acknowledgePath ?? '/counter/acknowledge';
?>
<?php if ($messages !== [] || $handover !== []): ?>
    <section class="staff-banners" aria-label="Messages and handover notes">
        <?php foreach ($messages as $message): ?>
            <div class="banner banner--message" role="alert">
                <?= icon('chat') ?>
                <span><strong><?= e($message['sender_name']) ?>:</strong> <?= e($message['body']) ?>
                <span class="muted">· <?= e(\App\Core\Clock::time($message['created_at'])) ?></span></span>
            </div>
        <?php endforeach; ?>
        <?php foreach ($handover as $note): ?>
            <div class="banner banner--handover" role="alert">
                <?= icon('receipt') ?>
                <span><strong>Handover from <?= e($note['author_name']) ?>:</strong> <?= e($note['body']) ?>
                <span class="muted">· <?= e(\App\Core\Clock::format($note['created_at'])) ?></span></span>
            </div>
        <?php endforeach; ?>
        <form method="post" action="<?= e(url($acknowledgePath)) ?>" class="inline-form">
            <?= csrf_field() ?><button class="btn btn--secondary btn--small">Mark all as read</button>
        </form>
    </section>
<?php endif; ?>
