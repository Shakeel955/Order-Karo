<?php
/** Terms of use for the ordering app. */
$cafe = $cafe ?? 'Order Karo';
$updated = $updated ?? '';
?>
<section class="card stack legal">
    <h2>Terms of use</h2>
    <p class="muted">Last updated <?= e($updated) ?></p>
    <p>By creating an account or ordering through the <?= e($cafe) ?> app you agree to these terms.</p>

    <h3>Your account</h3>
    <ul>
        <li>Give true details and keep your password private. You are responsible for what happens on your account.</li>
        <li>Tell the cafe at once if you think someone else is using it.</li>
        <li>The cafe may block or close an account that is misused.</li>
    </ul>

    <h3>Orders</h3>
    <ul>
        <li>An order is not made until it is confirmed. Unpaid orders expire after a short time.</li>
        <li>Prices and availability can change. The price shown at checkout is the price you pay.</li>
        <li>You can change or cancel an order from your phone until the cafe confirms it. After that, ask at the counter, where staff can add items, remove items or cancel.</li>
        <li>Pre-orders are paid at booking. Cash is not accepted for pre-orders.</li>
        <li>Tell us about allergies in the order note. We cannot guarantee any item is free from allergens.</li>
    </ul>

    <h3>Payments and refunds</h3>
    <ul>
        <li>You can pay by the methods shown at checkout, such as wallet, cash at the counter, or JazzCash and Easypaisa with a transaction ID. A payment is confirmed only when the cafe has checked it.</li>
        <li>If you cancel a paid order before it is prepared, you are refunded in full, to your wallet by default.</li>
        <li>Wallet money is for use at this cafe. It is not a bank account and earns no interest.</li>
        <li>Refunds after preparation are decided by the cafe.</li>
    </ul>

    <h3>Fair use</h3>
    <p>Do not try to break, overload or misuse the app, place false orders, or use another person's account.</p>

    <h3>Changes</h3>
    <p>We may update these terms and the app. The date above shows the latest version. Continuing to use the app means you accept the update.</p>

    <h3>Contact</h3>
    <p>Questions? Ask at the <?= e($cafe) ?> counter.</p>
    <p><a href="<?= e(url('/privacy')) ?>">Privacy policy</a> · <a href="<?= e(url('/sign-in')) ?>">Back to sign in</a></p>
</section>
