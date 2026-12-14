<?php
/** Favourite toggle form. Expects $itemId, $isFavourite. */
$itemId = (int) ($itemId ?? 0);
$isFavourite = !empty($isFavourite);
?>
<form method="post" action="<?= e(url('/menu/items/' . $itemId . '/favourite')) ?>" class="inline-form favourite-form" data-favourite-form>
    <?= csrf_field() ?>
    <button type="submit" class="btn btn--ghost btn--small favourite-btn<?= $isFavourite ? ' is-favourite' : '' ?>"
            aria-pressed="<?= $isFavourite ? 'true' : 'false' ?>"
            aria-label="<?= e($isFavourite ? __('Remove from favourites') : __('Add to favourites')) ?>">
        <span aria-hidden="true"><?= $isFavourite ? '♥' : '♡' ?></span>
        <span data-favourite-label><?= e($isFavourite ? __('Favourited') : __('Favourite')) ?></span>
    </button>
</form>
