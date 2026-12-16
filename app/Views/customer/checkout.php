<?php
/** Checkout: promo, loyalty, pre-order, enabled payment methods, pricing. */
$cart = $cart ?? ['lines' => [], 'total_paisa' => 0];
$problems = $problems ?? [];
$tables = $tables ?? [];
$orderingTable = $orderingTable ?? null;
$orderingMode = $orderingMode ?? 'counter';
$methods = $methods ?? [];
$pricing = $pricing ?? ['total_paisa' => $cart['total_paisa']];
$pricingError = $pricingError ?? null;
$promoCode = $promoCode ?? '';
$loyaltyPointsInput = (int) ($loyaltyPointsInput ?? 0);
$loyaltyFreeItemInput = !empty($loyaltyFreeItemInput);
$walletBalance = (int) ($walletBalance ?? 0);
$loyaltyBalance = (int) ($loyaltyBalance ?? 0);
$loyaltyBlock = (int) ($loyaltyBlock ?? 100);
$loyaltyValuePaisa = (int) ($loyaltyValuePaisa ?? 0);
$freeItem = $freeItem ?? null;
$freeItemInCart = !empty($freeItemInCart);
$wait = $wait ?? ['label' => ''];
$scheduledFor = $scheduledFor ?? '';
$selectedMethod = $selectedMethod ?? '';
$priceChanged = array_filter($problems, fn ($p) => $p['type'] === 'price_changed');
$blocking = array_filter($problems, fn ($p) => $p['type'] !== 'price_changed');
$isPreorder = $scheduledFor !== '';
$walletShortfall = max(0, (int) $pricing['total_paisa'] - $walletBalance);
?>
<?php if ($problems !== []): ?>
    <section class="card stack-small" role="alert">
        <h2><?= e(__('Before you order')) ?></h2>
        <?php foreach ($problems as $problem): ?>
            <p><?= icon('alert-circle') ?> <?= e($problem['message']) ?></p>
        <?php endforeach; ?>
        <?php if ($priceChanged !== [] && $blocking === []): ?>
            <form method="post" action="<?= e(url('/checkout/accept-price')) ?>">
                <?= csrf_field() ?><button class="btn btn--secondary btn--block"><?= e(__('Accept new prices')) ?></button>
            </form>
        <?php endif; ?>
        <?php if ($blocking !== []): ?>
            <a class="btn btn--secondary btn--block" href="<?= e(url('/cart')) ?>"><?= e(__('Fix your cart')) ?></a>
        <?php endif; ?>
    </section>
<?php endif; ?>

<section class="card stack-small">
    <h2><?= e(__('Your items')) ?></h2>
    <?php foreach ($cart['lines'] as $line): ?>
        <div class="row-between"><span><?= e($line['quantity']) ?> × <?= e($line['name']) ?><?php if (!empty($line['combo_id'])): ?> <span class="badge badge--group"><?= e(__('Combo')) ?></span><?php endif; ?></span><span><?= e(money($line['line_total_paisa'])) ?></span></div>
        <?php foreach ($line['options'] as $option): ?>
            <p class="muted"><?= e($option['group_name']) ?>: <?= e($option['option_name']) ?></p>
        <?php endforeach; ?>
        <?php foreach ($line['combo_snapshot'] ?? [] as $component): ?>
            <p class="muted">· <?= e($component['quantity'] ?? 1) ?> × <?= e($component['name'] ?? '') ?></p>
        <?php endforeach; ?>
        <?php if (!empty($line['stock_short'])): ?>
            <p class="badge badge--stock-problem"><?= icon('alert-circle') ?> <?= e(__('Not enough stock right now')) ?></p>
        <?php endif; ?>
    <?php endforeach; ?>
    <p class="wait-band"><?= icon('clock') ?> <?= e(__('Estimated wait')) ?>: <?= e($wait['label']) ?><?php if (!empty($wait['orders_ahead'])): ?> · <?= e($wait['orders_ahead']) ?> <?= e(__('orders ahead')) ?><?php endif; ?></p>
</section>

<form method="get" action="<?= e(url('/checkout')) ?>" class="card stack" id="pricing-form">
    <h2><?= e(__('Promo code and loyalty points')) ?></h2>
    <?php if ($pricingError !== null): ?>
        <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> <?= e($pricingError) ?></p>
    <?php endif; ?>
    <div class="field">
        <label for="promo_code"><?= e(__('Promo code')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
        <input id="promo_code" name="promo_code" value="<?= e($promoCode) ?>" maxlength="40" autocomplete="off" style="text-transform:uppercase">
    </div>
    <div class="field">
        <label for="loyalty_points"><?= e(__('Loyalty points to use')) ?></label>
        <input id="loyalty_points" name="loyalty_points" type="number" min="0" step="<?= e($loyaltyBlock) ?>"
               max="<?= e($loyaltyBalance) ?>" value="<?= e($loyaltyPointsInput ?: '') ?>" inputmode="numeric"
               placeholder="0">
        <p class="field-hint">
            <?= e(__('You have')) ?> <?= e($loyaltyBalance) ?> <?= e(__('points')) ?>.
            <?= e($loyaltyBlock) ?> <?= e(__('points give')) ?> <?= e(money($loyaltyValuePaisa)) ?> <?= e(__('off')) ?>.
        </p>
    </div>
    <?php if ($freeItem !== null): ?>
        <label class="option-row<?= !$freeItemInCart || $loyaltyBalance < $loyaltyBlock ? ' is-disabled' : '' ?>">
            <input type="checkbox" name="loyalty_free_item" value="1" <?= checked($loyaltyFreeItemInput) ?>
                   <?= !$freeItemInCart || $loyaltyBalance < $loyaltyBlock ? 'disabled' : '' ?>>
            <span><?= e(__('Use')) ?> <?= e($loyaltyBlock) ?> <?= e(__('points for a free')) ?> <?= e(\App\Services\MenuService::displayName($freeItem)) ?></span>
            <span class="muted">
                <?php if (!$freeItemInCart): ?><?= e(__('Add it to your cart first')) ?>
                <?php elseif ($loyaltyBalance < $loyaltyBlock): ?><?= e(__('Not enough points')) ?>
                <?php else: ?><?= e(__('Free item')) ?><?php endif; ?>
            </span>
        </label>
    <?php endif; ?>
    <input type="hidden" name="scheduled_for" value="<?= e($scheduledFor) ?>">
    <input type="hidden" name="payment_method" value="<?= e($selectedMethod) ?>">
    <button class="btn btn--secondary btn--block"><?= e(__('Apply promo and points')) ?></button>
</form>

<section class="card stack-small" aria-label="<?= e(__('Pricing')) ?>">
    <h2><?= e(__('Pricing')) ?></h2>
    <?= partial('partials/pricing-breakdown', ['pricing' => $pricing]) ?>
    <p class="muted"><?= e(__('Wallet balance')) ?>: <?= e(money($walletBalance)) ?><?php if ($walletShortfall > 0): ?> · <?= e(__('Short by')) ?> <?= e(money($walletShortfall)) ?> <a href="<?= e(url('/wallet')) ?>"><?= e(__('Top up')) ?></a><?php endif; ?></p>
</section>

<form method="post" action="<?= e(url('/orders')) ?>" class="stack" id="checkout-form">
    <?= csrf_field() ?>
    <input type="hidden" name="promo_code" value="<?= e($promoCode) ?>">
    <input type="hidden" name="loyalty_points" value="<?= e($loyaltyPointsInput) ?>">
    <?php if ($loyaltyFreeItemInput): ?><input type="hidden" name="loyalty_free_item" value="1"><?php endif; ?>

    <fieldset class="option-group">
        <legend><?= e(__('Where will you get it?')) ?></legend>
        <label class="option-row">
            <input type="radio" name="mode" value="table" <?= $orderingMode === 'table' ? 'checked' : '' ?>>
            <span><?= e(__('At my table')) ?></span><span class="muted"><?= e(__('We bring it to you')) ?></span>
        </label>
        <div class="field" id="table-field">
            <label for="table_number"><?= e(__('Table number')) ?></label>
            <select id="table_number" name="table_number">
                <option value=""><?= e(__('Choose your table')) ?></option>
                <?php foreach ($tables as $table): ?>
                    <option value="<?= e($table['number']) ?>" <?= selected($orderingTable === $table['number']) ?>>
                        <?= e(__('Table')) ?> <?= e($table['number']) ?><?= $table['area_name'] ? ' · ' . e($table['area_name']) : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <label class="option-row">
            <input type="radio" name="mode" value="counter" <?= $orderingMode !== 'table' ? 'checked' : '' ?>>
            <span><?= e(__('At the counter')) ?></span><span class="muted"><?= e(__('Collect when ready')) ?></span>
        </label>
    </fieldset>

    <fieldset class="option-group">
        <legend><?= e(__('Pre-order')) ?></legend>
        <label class="option-row">
            <input type="checkbox" name="is_preorder" value="1" id="is-preorder" <?= checked($isPreorder) ?>>
            <span><?= e(__('Schedule pickup for later')) ?></span>
            <span class="muted"><?= e(__('Paid online or by wallet only')) ?></span>
        </label>
        <div class="field" id="preorder-field">
            <label for="scheduled_for"><?= e(__('Pickup time')) ?></label>
            <input id="scheduled_for" name="scheduled_for" type="datetime-local" value="<?= e($scheduledFor) ?>">
            <p class="field-hint">
                <?= e(__('At least')) ?> <?= e($preorderMinMinutes ?? 20) ?> <?= e(__('minutes ahead, at most')) ?>
                <?= e($preorderMaxHours ?? 24) ?> <?= e(__('hours ahead, inside opening hours. Cash is not allowed for pre-orders.')) ?>
            </p>
        </div>
    </fieldset>

    <fieldset class="option-group" id="payment-methods">
        <legend><?= e(__('How will you pay?')) ?></legend>
        <?= partial('partials/payment-methods', [
            'methods' => $methods,
            'selectedMethod' => $selectedMethod,
            'walletBalance' => $walletBalance,
            'totalPaisa' => (int) $pricing['total_paisa'],
            'isPreorder' => $isPreorder,
        ]) ?>
    </fieldset>

    <div class="field">
        <label for="customer_note"><?= e(__('Note')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
        <input id="customer_note" name="customer_note" maxlength="300" placeholder="<?= e(__('Anything we should know?')) ?>">
    </div>

    <button class="btn btn--primary btn--block" <?= $problems !== [] || $pricingError !== null || $methods === [] ? 'disabled' : '' ?>>
        <?= e(__('Place order')) ?> · <?= e(money($pricing['total_paisa'])) ?>
    </button>
    <?php if ($problems !== []): ?><p class="muted"><?= e(__('Fix the points above first, then place your order.')) ?></p><?php endif; ?>
    <?php if ($pricingError !== null): ?><p class="muted"><?= e(__('Fix the promo code or points above, then place your order.')) ?></p><?php endif; ?>
    <p class="muted"><?= e(__('Unpaid orders expire after')) ?> <?= e(setting('unpaid_expiry_minutes')) ?> <?= e(__('minutes. Nothing is made until payment is confirmed.')) ?></p>
</form>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
    var tableField = document.getElementById('table-field');
    var preorderToggle = document.getElementById('is-preorder');
    var preorderField = document.getElementById('preorder-field');
    var scheduled = document.getElementById('scheduled_for');
    function syncMode() {
        var mode = document.querySelector('input[name="mode"]:checked');
        var atTable = mode && mode.value === 'table';
        tableField.style.display = atTable ? '' : 'none';
        document.getElementById('table_number').required = atTable;
    }
    function syncPreorder() {
        var on = preorderToggle.checked;
        preorderField.style.display = on ? '' : 'none';
        scheduled.required = on;
        if (!on) scheduled.value = '';
        document.querySelectorAll('[data-payment-method="cash"]').forEach(function (input) {
            input.disabled = on;
            var row = input.closest('.option-row');
            if (row) row.classList.toggle('is-disabled', on);
            if (on && input.checked) {
                var next = document.querySelector('[data-payment-method]:not([disabled])');
                if (next) next.checked = true;
            }
        });
    }
    document.querySelectorAll('input[name="mode"]').forEach(function (el) { el.addEventListener('change', syncMode); });
    preorderToggle.addEventListener('change', syncPreorder);
    syncMode();
    syncPreorder();
})();
</script>
