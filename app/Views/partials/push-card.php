<?php
/** "Order ready" phone alerts toggle (Web Push). Shown only when the server has VAPID keys. */
if (!\App\Services\PushService::enabled()) {
    return;
}
?>
<aside class="get-app get-app--card" data-push-card data-push-key="<?= e(\App\Services\PushService::publicKey()) ?>" hidden>
    <div class="get-app__body">
        <strong><?= e(__('Order ready alerts')) ?></strong>
        <span data-push-status><?= e(__('Get a notification on this phone when your order is ready.')) ?></span>
    </div>
    <div class="get-app__actions">
        <button type="button" class="btn btn--primary btn--small" data-push-on><?= e(__('Turn on')) ?></button>
        <button type="button" class="btn btn--secondary btn--small" data-push-off hidden><?= e(__('Turn off')) ?></button>
    </div>
</aside>
