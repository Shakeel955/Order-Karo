<?php
/** Manual payments waiting for the counter to check. Expects $verify (list), $verifyBase ('/counter' or '/admin'). */
$verify = $verify ?? [];
$verifyBase = $verifyBase ?? '/counter';
?>
<section class="card stack verify-queue" id="payments-to-verify" aria-labelledby="verify-title">
    <h2 id="verify-title">Payments to verify <span class="count-bubble" data-verify-count><?= count($verify) ?></span></h2>
    <?php if ($verify === []): ?>
        <p class="muted">Nothing to check. JazzCash and Easypaisa payments appear here once a customer sends the transaction ID.</p>
    <?php endif; ?>
    <?php foreach ($verify as $p): ?>
        <?php $waiting = max(0, (int) floor((time() - strtotime($p['submitted_at'] . ' UTC')) / 60)); ?>
        <article class="verify-card" data-payment="<?= e($p['id']) ?>">
            <div class="row-between">
                <strong>Order <?= e($p['order_number']) ?> · <?= e(money($p['amount_paisa'])) ?></strong>
                <span class="badge badge--amber"><?= e(payment_method_label($p['method'])) ?></span>
            </div>
            <p class="muted"><?= e($p['customer_name'] ?? 'Customer') ?> · waiting <?= e($waiting) ?> min</p>
            <dl class="pay-account">
                <div><dt>Transaction ID</dt><dd class="pay-number"><?= e($p['txn_id']) ?></dd></div>
                <div><dt>Sent from</dt><dd><?= e($p['sender_number']) ?></dd></div>
            </dl>
            <?php if (!empty($p['proof_key'])): ?>
                <a href="<?= e(url($verifyBase . '/payments/' . $p['id'] . '/proof')) ?>" target="_blank" rel="noopener"><img class="proof-thumb" src="<?= e(url($verifyBase . '/payments/' . $p['id'] . '/proof')) ?>" alt="Payment screenshot" loading="lazy"></a>
            <?php endif; ?>
            <form method="post" action="<?= e(url($verifyBase . '/payments/' . $p['id'] . '/approve')) ?>" class="verify-approve">
                <?= csrf_field() ?>
                <label for="seen-<?= e($p['id']) ?>">Amount you received (Rs)</label>
                <input id="seen-<?= e($p['id']) ?>" name="amount_seen" inputmode="decimal" placeholder="Amount in rupees" required>
                <button class="btn btn--primary btn--small">Approve</button>
            </form>
            <form method="post" action="<?= e(url($verifyBase . '/payments/' . $p['id'] . '/reject')) ?>" class="verify-reject">
                <?= csrf_field() ?>
                <label for="why-<?= e($p['id']) ?>">Reason to reject</label>
                <input id="why-<?= e($p['id']) ?>" name="reason" placeholder="e.g. No payment of this amount found" required>
                <button class="btn btn--secondary btn--small">Reject</button>
            </form>
        </article>
    <?php endforeach; ?>
</section>
