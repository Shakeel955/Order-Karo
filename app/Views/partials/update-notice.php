<?php
/** Shown only inside the installed Android app when a newer APK is published (Settings: app_version). */
$latest = trim((string) \App\Core\Settings::get('app_version'));
$apk = trim((string) \App\Core\Settings::get('app_apk_url'));
if ($latest === '' || !str_starts_with($apk, 'https://')) {
    return;
}
?>
<aside class="banner banner--info" data-update-notice data-latest="<?= e($latest) ?>" hidden>
    <?= icon('alert-circle') ?>
    <span><strong><?= e(__('A new version of the app is available.')) ?></strong>
        <a href="<?= e($apk) ?>" rel="noopener" download><?= e(__('Download update')) ?></a></span>
</aside>
