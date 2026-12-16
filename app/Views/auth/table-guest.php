<?php
/** Table QR landing for visitors who are not signed in: order as a guest, or sign in. */
$table = $table ?? ['number' => ''];
$next = '/menu?mode=table';
?>
<section class="card auth-card">
    <header class="auth-card__header">
        <p><?= e(__('Table')) ?> <?= e($table['number']) ?></p>
        <h2><?= e(__('Order from your table')) ?></h2>
        <span><?= e(__('No account needed. Tell us your name so we can find you, then pick your items.')) ?></span>
    </header>
    <form method="post" action="<?= e(url('/t/' . rawurlencode((string) $table['number']) . '/guest')) ?>" class="stack">
        <?= csrf_field() ?>
        <div class="field">
            <label for="guest-name"><?= e(__('Your name')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
            <input type="text" id="guest-name" name="name" maxlength="40" autocomplete="given-name" value="<?= old('name') ?>">
        </div>
        <button class="btn btn--primary btn--block"><?= e(__('Order as guest')) ?></button>
    </form>
    <p class="auth-switch"><?= e(__('Have an account?')) ?>
        <a href="<?= e(url('/sign-in?next=' . rawurlencode($next))) ?>"><?= e(__('Sign in')) ?></a>
        · <a href="<?= e(url('/sign-up')) ?>"><?= e(__('Create an account')) ?></a></p>
</section>
