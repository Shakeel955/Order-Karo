<?php
/** Privacy policy. Plain language; names the data the app really keeps. */
$cafe = $cafe ?? 'Order Karo';
$updated = $updated ?? '';
?>
<section class="card stack legal">
    <h2>Privacy policy</h2>
    <p class="muted">Last updated <?= e($updated) ?></p>
    <p><?= e($cafe) ?> ("we") runs this ordering app for the cafe. This page explains what we keep about you and why.</p>

    <h3>What we collect</h3>
    <ul>
        <li><strong>Account details:</strong> your name, student ID or username, class, mobile number and email, and a scrambled (hashed) password. We never store your password in readable form.</li>
        <li><strong>Orders and payments:</strong> what you order, when, the table or counter, the amount, how you paid, transaction IDs you enter for JazzCash or Easypaisa, receipts and refunds.</li>
        <li><strong>Wallet and loyalty:</strong> your wallet balance and transactions, and loyalty points.</li>
        <li><strong>Phone alerts:</strong> if you turn on "Order ready alerts", a push subscription for your device. You can turn it off any time.</li>
        <li><strong>Security records:</strong> sign-in attempts, your IP address and device type, so we can spot misuse.</li>
        <li><strong>Feedback:</strong> ratings and comments you choose to send.</li>
    </ul>

    <h3>Why we use it</h3>
    <ul>
        <li>To take, prepare, deliver and charge for your orders, and to give refunds.</li>
        <li>To tell you when your order is ready, and to email receipts you ask for.</li>
        <li>To keep accounts and money safe, and to keep the cafe's accounts accurate.</li>
        <li>To send cafe offers by email only if you opted in. You can opt out in your profile.</li>
    </ul>

    <h3>Who sees it</h3>
    <p>Cafe staff see what they need for their job: the counter and kitchen see your orders, and Admins can see accounts and payments. We do not sell your data or share it for advertising.</p>
    <p>We use trusted service providers to run the app: hosting (Vercel), the database (Supabase), email delivery (Brevo), and Google if you choose Google sign-in. They process data only to provide those services.</p>

    <h3>Cookies</h3>
    <p>We use a sign-in session cookie so you stay signed in, and a security cookie to protect forms. We do not use advertising or tracking cookies.</p>

    <h3>How long we keep it</h3>
    <p>Order, payment and refund records are kept for the cafe's accounting and audit needs. Other records are kept while your account is active. Sign-in and error logs are cleared regularly.</p>

    <h3>Your choices</h3>
    <ul>
        <li>You can see and update your details in your profile.</li>
        <li>You can sign out of other devices from your profile.</li>
        <li>To correct, export or delete your account, ask at the cafe counter. Records we must keep for accounting stay, but are kept private.</li>
    </ul>

    <h3>Contact</h3>
    <p>Questions about this policy? Ask at the <?= e($cafe) ?> counter.</p>
    <p><a href="<?= e(url('/terms')) ?>">Terms of use</a> · <a href="<?= e(url('/sign-in')) ?>">Back to sign in</a></p>
</section>
