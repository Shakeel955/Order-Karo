<?php
/**
 * Send a message to the other screen and leave a handover note (COM-02/05).
 * Expects: $messagePath, $handoverPath, $otherScreen label, $ownAudience.
 */
$messagePath = $messagePath ?? '/counter/messages';
$handoverPath = $handoverPath ?? '/counter/handover';
$otherScreen = $otherScreen ?? 'kitchen';
$ownAudience = $ownAudience ?? 'counter';
?>
<section class="card stack">
    <h2>Message the <?= e($otherScreen) ?></h2>
    <form method="post" action="<?= e(url($messagePath)) ?>" class="stack-small">
        <?= csrf_field() ?>
        <label class="visually-hidden" for="staff-message">Message, up to 200 characters</label>
        <input id="staff-message" name="body" maxlength="200" required placeholder="Short message, up to 200 characters">
        <button class="btn btn--secondary">Send message</button>
    </form>
    <div class="divider"></div>
    <h2>Handover note</h2>
    <form method="post" action="<?= e(url($handoverPath)) ?>" class="stack-small">
        <?= csrf_field() ?>
        <label for="handover-audience">For</label>
        <select id="handover-audience" name="audience">
            <option value="<?= e($ownAudience) ?>">Next <?= e($ownAudience) ?> shift</option>
            <option value="all_staff">All staff</option>
        </select>
        <label class="visually-hidden" for="handover-body">Handover note, up to 500 characters</label>
        <textarea id="handover-body" name="body" maxlength="500" rows="3" required placeholder="What the next shift must know"></textarea>
        <button class="btn btn--secondary">Save handover note</button>
    </form>
</section>
