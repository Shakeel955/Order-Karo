<?php
/** Order tracking: timeline, pricing, refunds, receipt, feedback, cancel, reorder. */
$order = $order ?? [];
$items = $items ?? [];
$payments = $payments ?? [];
$history = $history ?? [];
$paid = $paid ?? null;
$cursor = $cursor ?? 0;
$refunds = $refunds ?? [];
$receipt = $receipt ?? null;
$feedback = $feedback ?? null;
$canRate = !empty($canRate);
$methods = $methods ?? [];
$walletBalance = (int) ($walletBalance ?? 0);
$cancelReasons = $cancelReasons ?? [];
$canEdit = !empty($canEdit);
$editBlocker = $editBlocker ?? null;
$canAddMore = !empty($canAddMore);
$addOns = $addOns ?? [];
$parentOrder = $parentOrder ?? null;
$steps = ['placed', 'awaiting_payment', 'confirmed', 'preparing', 'ready', 'completed'];
if (($order['status'] ?? '') === 'scheduled') {
    $steps = ['placed', 'awaiting_payment', 'scheduled', 'confirmed', 'preparing', 'ready', 'completed'];
}
$currentIndex = array_search($order['status'], $steps, true);
$active = !in_array($order['status'], ['completed', 'cancelled', 'refunded'], true);
$isPreorder = (int) ($order['is_preorder'] ?? 0) === 1 || !empty($order['scheduled_for']);
$canCancel = in_array($order['status'], ['placed', 'awaiting_payment', 'scheduled', 'confirmed'], true);
$pricing = [
    'subtotal_paisa' => (int) $order['subtotal_paisa'],
    'happy_hour_discount_paisa' => (int) ($order['happy_hour_discount_paisa'] ?? 0),
    'account_discount_paisa' => (int) ($order['account_discount_paisa'] ?? 0),
    'promo_discount_paisa' => (int) ($order['promo_discount_paisa'] ?? 0),
    'loyalty_discount_paisa' => (int) ($order['loyalty_discount_paisa'] ?? 0),
    'loyalty_points_redeemed' => (int) ($order['loyalty_points_redeemed'] ?? 0),
    'tax_paisa' => (int) $order['tax_paisa'],
    'tax_rate_bp' => (int) ($order['tax_rate_bp'] ?? 0),
    'prices_include_tax' => (int) ($order['prices_include_tax'] ?? 0) === 1,
    'total_paisa' => (int) $order['total_paisa'],
];
?>
<div id="order-tracking" data-token="<?= e($order['public_id']) ?>" data-cursor="<?= e($cursor) ?>">
    <section class="card stack">
        <div class="row-between">
            <h2><?= e(__('Order')) ?> <?= e($order['number']) ?></h2>
            <span id="tracking-status" data-status="<?= e($order['status']) ?>"><?= status_badge($order['status']) ?></span>
        </div>
        <p><?= partial('partials/order-badges', ['order' => $order]) ?></p>
        <p class="muted">
            <?= $order['table_number'] ? e(__('Table')) . ' ' . e($order['table_number']) : e(__('Collect at the counter')) ?> ·
            <?= e(__('Placed')) ?> <?= e(\App\Core\Clock::format($order['placed_at'])) ?> ·
            <?= e(__(payment_method_label($order['payment_method']))) ?>
        </p>
        <?php if ($isPreorder && !empty($order['scheduled_for'])): ?>
            <p class="banner banner--info"><?= icon('clock') ?> <?= e(__('Pre-order pickup')) ?>: <strong><?= e(\App\Core\Clock::format($order['scheduled_for'])) ?></strong>
            <?php if ($order['status'] === 'scheduled'): ?> · <?= e(__('It enters the kitchen queue shortly before pickup.')) ?><?php endif; ?></p>
        <?php endif; ?>
        <?php if (in_array($order['status'], ['cancelled', 'refunded'], true)): ?>
            <p><?= icon('alert-circle') ?> <?= e(__(status_label($order['status']))) ?><?= !empty($order['cancel_reason']) ? ': ' . e($order['cancel_reason']) : '' ?>.
            <?= $paid !== null && $refunds === [] ? e(__('Your payment record is kept; ask the cafe about a refund.')) : ($paid === null ? e(__('No money was taken.')) : '') ?></p>
        <?php else: ?>
            <ol class="timeline">
                <?php foreach ($steps as $index => $step): ?>
                    <?php
                    $at = null;
                    foreach ($history as $entry) {
                        if ($entry['to_status'] === $step) {
                            $at = $entry['created_at'];
                        }
                    }
                    ?>
                    <li>
                        <span class="dot <?= $currentIndex !== false && $index < $currentIndex ? 'done' : ($index === $currentIndex ? 'current' : '') ?>"></span>
                        <span><?= e(__(status_label($step))) ?></span>
                        <?php if ($at !== null): ?><time><?= e(\App\Core\Clock::time($at)) ?></time><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
        <?php if ($order['status'] === 'ready'): ?>
            <p class="wait-band"><?= icon('check-circle') ?> <?= e(__('Ready!')) ?> <?= $order['table_number'] ? e(__('It is on its way to Table')) . ' ' . e($order['table_number']) . '.' : e(__('Please collect it at the counter.')) ?></p>
        <?php endif; ?>
    </section>

    <section class="card stack-small">
        <h2><?= e(__('Items')) ?></h2>
        <?php foreach ($items as $item): ?>
            <div class="row-between">
                <span><?= e($item['quantity']) ?> × <?= e($item['name']) ?><?php if (!empty($item['combo_id'])): ?> <span class="badge badge--group"><?= e(__('Combo')) ?></span><?php endif; ?></span>
                <span><?= status_badge($item['status']) ?> <?= e(money($item['line_total_paisa'])) ?></span>
            </div>
            <?php if ($canEdit): ?>
                <form method="post" action="<?= e(url('/orders/' . $order['public_id'] . '/items/' . $item['id'])) ?>" class="row-between">
                    <?= csrf_field() ?>
                    <span style="display:flex;gap:8px">
                        <button class="btn btn--secondary btn--small" name="quantity" value="<?= e(max(0, (int) $item['quantity'] - 1)) ?>" aria-label="<?= e(__('One less')) ?> <?= e($item['name']) ?>" <?= (int) $item['quantity'] <= 1 ? 'disabled' : '' ?>>−</button>
                        <button class="btn btn--secondary btn--small" name="quantity" value="<?= e(min(20, (int) $item['quantity'] + 1)) ?>" aria-label="<?= e(__('One more')) ?> <?= e($item['name']) ?>" <?= (int) $item['quantity'] >= 20 ? 'disabled' : '' ?>>+</button>
                    </span>
                    <?php if (count($items) > 1): ?><button class="linklike linklike--danger" name="quantity" value="0"><?= e(__('Remove')) ?></button><?php endif; ?>
                </form>
            <?php endif; ?>
            <?php foreach ($item['options'] as $option): ?>
                <p class="muted"><?= e($option['group_name']) ?>: <?= e($option['option_name']) ?></p>
            <?php endforeach; ?>
            <?php foreach (!empty($item['combo_snapshot']) ? (json_decode((string) $item['combo_snapshot'], true) ?: []) : [] as $component): ?>
                <p class="muted">· <?= e($component['quantity'] ?? 1) ?> × <?= e($component['name'] ?? '') ?></p>
            <?php endforeach; ?>
            <?php if (!empty($item['note'])): ?><p class="muted"><?= e(__('Note')) ?>: <?= e($item['note']) ?></p><?php endif; ?>
        <?php endforeach; ?>
        <?= partial('partials/pricing-breakdown', ['pricing' => $pricing]) ?>
        <?php if ($addOns !== []): ?>
            <h3><?= e(__('Added later')) ?></h3>
            <?php $combined = (int) $order['total_paisa']; ?>
            <?php foreach ($addOns as $addOn): ?>
                <?php if (!in_array($addOn['status'], ['cancelled', 'refunded'], true)) { $combined += (int) $addOn['total_paisa']; } ?>
                <div class="row-between">
                    <a href="<?= e(url('/orders/' . $addOn['public_id'])) ?>"><?= e($addOn['number']) ?></a>
                    <span><?= status_badge($addOn['status']) ?> <?= e(money($addOn['total_paisa'])) ?></span>
                </div>
            <?php endforeach; ?>
            <div class="row-between"><strong><?= e(__('Total with add-ons')) ?></strong><strong><?= e(money($combined)) ?></strong></div>
        <?php endif; ?>
        <?php if ($parentOrder !== null): ?>
            <p class="muted"><?= icon('alert-circle') ?> <?= e(__('Added to order')) ?> <a href="<?= e(url('/orders/' . $parentOrder['public_id'])) ?>"><?= e($parentOrder['number']) ?></a>.</p>
        <?php endif; ?>
        <?php if ($paid !== null): ?>
            <p class="muted"><?= icon('check-circle') ?> <?= e(__('Paid')) ?> <?= e(money($paid['amount_paisa'])) ?> <?= e(__('by')) ?> <?= e(__(payment_method_label($paid['method']))) ?>, <?= e(\App\Core\Clock::format($paid['confirmed_at'])) ?>.</p>
        <?php elseif ($active): ?>
            <p class="muted"><?= e(__('Not paid yet. The kitchen starts once payment is confirmed.')) ?></p>
        <?php endif; ?>
        <?php foreach ($payments as $payment): ?>
            <?php if (($payment['status'] ?? '') === 'submitted'): ?>
                <p class="banner banner--info" role="status"><?= icon('clock') ?> <?= e(__('Payment sent. The counter is checking it.')) ?> <a href="<?= e(url('/orders/' . $order['public_id'] . '/pay-manual')) ?>"><?= e(__('View details')) ?></a></p>
            <?php elseif (($payment['status'] ?? '') === 'pending' && \App\Services\PaymentService::isManual((string) $payment['method']) && in_array($order['status'], ['placed', 'awaiting_payment'], true)): ?>
                <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> <?= e(__('Send your payment, then enter the transaction ID.')) ?> <a href="<?= e(url('/orders/' . $order['public_id'] . '/pay-manual')) ?>"><?= e(__('Pay now')) ?></a></p>
            <?php elseif (($payment['status'] ?? '') === 'rejected' && $paid === null): ?>
                <p class="banner banner--warning" role="alert"><?= icon('alert-circle') ?> <?= e(__('Payment not accepted')) ?>: <?= e($payment['failure_reason'] ?? '') ?></p>
            <?php endif; ?>
            <?php if (($payment['status'] ?? '') === 'pending_verification'): ?>
                <p class="banner banner--warning" role="alert"><?= icon('clock') ?> <?= e(__('Payment pending verification')) ?> (<?= e(__(payment_method_label($payment['method']))) ?>). <?= e(__('Do not pay again — the cafe is checking with the gateway.')) ?></p>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if ($receipt !== null): ?>
            <a class="btn btn--secondary btn--block" href="<?= e(url('/orders/' . $order['public_id'] . '/receipt')) ?>"><?= icon('receipt') ?> <?= e(__('View receipt')) ?> <?= e($receipt['number']) ?></a>
        <?php endif; ?>
    </section>

    <?php if ($refunds !== []): ?>
        <section class="card stack-small">
            <h2><?= e(__('Refunds')) ?></h2>
            <?php foreach ($refunds as $refund): ?>
                <div class="row-between">
                    <span>
                        <strong><?= e(money($refund['amount_paisa'])) ?></strong> ·
                        <?= e($refund['method'] === 'wallet' ? __('Wallet') : ($refund['method'] === 'original' ? __('Original method') : __(ucfirst((string) $refund['method'])))) ?>
                        <br><span class="muted"><?= e($refund['reason']) ?> · <?= e(\App\Core\Clock::format($refund['completed_at'] ?? $refund['created_at'])) ?></span>
                    </span>
                    <?= status_badge($refund['status'] === 'pending_approval' ? 'pending' : $refund['status']) ?>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($active && $paid === null && in_array($order['status'], ['placed', 'awaiting_payment'], true) && !array_filter($payments, fn ($p) => ($p['status'] ?? '') === 'submitted')): ?>
        <section class="card stack">
            <h2><?= e(__('Pay for this order')) ?></h2>
            <?php if ($isPreorder): ?>
                <p class="banner banner--info"><?= icon('clock') ?> <?= e(__('Pre-orders are paid online or by wallet. Cash is not allowed.')) ?></p>
            <?php endif; ?>
            <form method="post" action="<?= e(url('/orders/' . $order['public_id'] . '/pay')) ?>" class="stack">
                <?= csrf_field() ?>
                <?= partial('partials/payment-methods', [
                    'methods' => $methods,
                    'selectedMethod' => (string) $order['payment_method'],
                    'walletBalance' => $walletBalance,
                    'totalPaisa' => (int) $order['total_paisa'],
                    'isPreorder' => $isPreorder,
                ]) ?>
                <button class="btn btn--primary btn--block" <?= $methods === [] ? 'disabled' : '' ?>><?= e(__('Continue to pay')) ?> · <?= e(money($order['total_paisa'])) ?></button>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($active && $canAddMore): ?>
        <section class="card stack">
            <h2><?= e(__('Change this order')) ?></h2>
            <p class="muted"><?= e(__('Use − and + above to change a quantity or remove an item, or add more items. You can change it until the cafe confirms it.')) ?></p>
            <a class="btn btn--secondary btn--block" href="<?= e(url('/orders/' . $order['public_id'] . '/add-more')) ?>"><?= icon('receipt') ?> <?= e(__('Add more items')) ?></a>
        </section>
    <?php elseif ($active && in_array($order['status'], ['scheduled', 'confirmed', 'preparing', 'ready'], true)): ?>
        <section class="card stack-small">
            <h2><?= e(__('Need to change something?')) ?></h2>
            <p class="muted"><?= e(__('This order is confirmed, so it can no longer be changed from your phone. Please ask at the counter. The counter or an Admin can add or remove items.')) ?></p>
        </section>
    <?php elseif ($active && $editBlocker !== null && in_array($order['status'], ['placed', 'awaiting_payment'], true)): ?>
        <section class="card stack-small">
            <h2><?= e(__('Change this order')) ?></h2>
            <p class="muted"><?= e($editBlocker) ?></p>
        </section>
    <?php endif; ?>

    <?php if ($canCancel): ?>
        <section class="card stack">
            <h2><?= e(__('Cancel this order')) ?></h2>
            <?php if ($paid !== null): ?>
                <p class="muted"><?= e(__('This order is paid. Cancelling refunds it in full.')) ?></p>
            <?php endif; ?>
            <form method="post" action="<?= e(url('/orders/' . $order['public_id'] . '/cancel')) ?>" class="stack"
                  data-confirm="<?= e(__('Cancel this order?')) ?>">
                <?= csrf_field() ?>
                <div class="field">
                    <label for="cancel-reason"><?= e(__('Reason')) ?></label>
                    <select id="cancel-reason" name="reason">
                        <?php foreach ($cancelReasons as $reason): ?>
                            <option value="<?= e($reason) ?>"><?= e(__($reason)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="cancel-reason-other"><?= e(__('More detail')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
                    <input id="cancel-reason-other" name="reason_other" maxlength="200">
                </div>
                <?php if ($paid !== null): ?>
                    <fieldset class="option-group">
                        <legend><?= e(__('Refund to')) ?></legend>
                        <label class="option-row"><input type="radio" name="refund_method" value="wallet" checked><span><?= e(__('Wallet')) ?></span><span class="muted"><?= e(__('Balance')) ?>: <?= e(money($walletBalance)) ?></span></label>
                        <label class="option-row"><input type="radio" name="refund_method" value="original"><span><?= e(__('Original payment method')) ?></span><span class="muted"><?= e(__(payment_method_label($paid['method']))) ?></span></label>
                    </fieldset>
                <?php endif; ?>
                <button class="btn btn--danger btn--block"><?= e(__('Cancel this order')) ?></button>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($feedback !== null): ?>
        <section class="card stack-small">
            <h2><?= e(__('Your feedback')) ?></h2>
            <p class="rating-stars" aria-label="<?= e($feedback['rating']) ?> / 5"><?= str_repeat('★', (int) $feedback['rating']) . str_repeat('☆', 5 - (int) $feedback['rating']) ?></p>
            <?php if (!empty($feedback['comment'])): ?><p><?= e($feedback['comment']) ?></p><?php endif; ?>
        </section>
    <?php elseif ($canRate): ?>
        <section class="card stack">
            <h2><?= e(__('Rate this order')) ?></h2>
            <form method="post" action="<?= e(url('/orders/' . $order['public_id'] . '/feedback')) ?>" class="stack">
                <?= csrf_field() ?>
                <fieldset class="option-group">
                    <legend><?= e(__('Overall rating')) ?></legend>
                    <div class="rating-row">
                        <?php for ($star = 1; $star <= 5; $star++): ?>
                            <label class="rating-choice">
                                <input type="radio" name="rating" value="<?= e($star) ?>" required>
                                <span><?= e($star) ?> ★</span>
                            </label>
                        <?php endfor; ?>
                    </div>
                </fieldset>
                <?php foreach ($items as $item): ?>
                    <div class="field">
                        <label for="item-rating-<?= e($item['id']) ?>"><?= e($item['name']) ?></label>
                        <select id="item-rating-<?= e($item['id']) ?>" name="item_ratings[<?= e($item['id']) ?>]">
                            <option value="0"><?= e(__('No rating')) ?></option>
                            <?php for ($star = 1; $star <= 5; $star++): ?>
                                <option value="<?= e($star) ?>"><?= e($star) ?> ★</option>
                            <?php endfor; ?>
                        </select>
                    </div>
                <?php endforeach; ?>
                <div class="field">
                    <label for="feedback-comment"><?= e(__('Comment')) ?> <span class="muted">(<?= e(__('optional')) ?>)</span></label>
                    <textarea id="feedback-comment" name="comment" maxlength="500" rows="3"></textarea>
                </div>
                <button class="btn btn--primary btn--block"><?= e(__('Send feedback')) ?></button>
            </form>
        </section>
    <?php endif; ?>

    <div class="row-between">
        <a href="<?= e(url('/orders')) ?>">← <?= e(__('All orders')) ?></a>
        <form method="post" action="<?= e(url('/orders/' . $order['public_id'] . '/reorder')) ?>" class="inline-form">
            <?= csrf_field() ?>
            <button class="linklike"><?= e(__('Reorder these items')) ?></button>
        </form>
    </div>
</div>
