<?php
/**
 * "Get the app" prompt (Phase 5). $variant: 'banner' (dismissible, shown on Android and iPhone browsers)
 * or 'card' (always visible on the profile page, every device). Never shown inside the installed app.
 */
$variant = $variant ?? 'banner';
$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
$android = stripos($ua, 'Android') !== false;
$ios = (bool) preg_match('/iPhone|iPad|iPod/i', $ua);
$apk = trim((string) \App\Core\Settings::get('app_apk_url'));
$version = trim((string) \App\Core\Settings::get('app_version'));
$size = trim((string) \App\Core\Settings::get('app_size'));
$sha = trim((string) \App\Core\Settings::get('app_sha256'));
$changelog = trim((string) \App\Core\Settings::get('app_changelog'));
$hasApk = $apk !== '' && str_starts_with($apk, 'https://');
if ($variant === 'banner' && !$android && !$ios) {
    return;
}
?>
<aside class="get-app get-app--<?= e($variant) ?>" data-get-app="<?= e($variant) ?>" <?= $variant === 'banner' ? 'hidden' : '' ?> aria-label="<?= e(__('Get the app')) ?>">
    <img class="get-app__icon" src="<?= e(asset('brand/icon-192.png')) ?>" alt="" width="48" height="48">
    <div class="get-app__body">
        <strong><?= e(__('Get the Order Karo app')) ?></strong>
        <?php if ($android && $hasApk): ?>
            <span><?= e(__('Order faster from your home screen.')) ?><?= $version !== '' ? ' · v' . e($version) : '' ?><?= $size !== '' ? ' · ' . e($size) : '' ?></span>
        <?php elseif ($ios): ?>
            <span><?= e(__('On iPhone: tap Share, then Add to Home Screen.')) ?></span>
        <?php else: ?>
            <span><?= e(__('Add Order Karo to your home screen for one-tap ordering.')) ?></span>
        <?php endif; ?>
    </div>
    <div class="get-app__actions">
        <?php if ($android && $hasApk): ?>
            <a class="btn btn--primary btn--small" href="<?= e($apk) ?>" rel="noopener" download><?= e(__('Download app')) ?></a>
        <?php endif; ?>
        <button type="button" class="btn btn--primary btn--small" data-install hidden><?= e(__('Install')) ?></button>
        <?php if ($variant === 'banner'): ?>
            <button type="button" class="btn btn--secondary btn--small" data-get-app-dismiss aria-label="<?= e(__('Dismiss')) ?>"><?= e(__('Not now')) ?></button>
        <?php endif; ?>
    </div>
    <?php if ($android && $hasApk): ?>
        <details class="get-app__steps">
            <summary><?= e(__('How to install')) ?></summary>
            <ol>
                <li><?= e(__('Tap Download app and open the file when it finishes.')) ?></li>
                <li><?= e(__('If Android asks, allow installs from this browser, then tap Install.')) ?></li>
                <li><?= e(__('Open Order Karo and sign in with the same account.')) ?></li>
            </ol>
            <?php if ($changelog !== ''): ?><p class="muted"><?= e(__('What is new')) ?>: <?= e($changelog) ?></p><?php endif; ?>
            <?php if ($sha !== ''): ?><p class="muted get-app__sha"><?= e(__('Checksum (SHA-256)')) ?>: <code><?= e($sha) ?></code></p><?php endif; ?>
        </details>
    <?php endif; ?>
</aside>
