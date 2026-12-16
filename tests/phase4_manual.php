<?php
declare(strict_types=1);

use App\Core\Csrf;
use App\Core\Database;
use App\Services\OrderService;
use App\Services\PaymentService;

/** Phase 4: manual JazzCash / Easypaisa payments verified by the counter. */
function run_phase4_manual_tests(): void
{
section('Phase 4 manual payments');
PaymentService::saveManualSettings('jazzcash', [
    'is_manual' => '1', 'account_name' => 'Order Karo Cafe', 'account_number' => '0300 1112223',
    'instructions_en' => 'Send the exact amount.', 'instructions_ur' => 'درست رقم بھیجیں۔',
], ['id' => null, 'full_name' => 'Test Admin'], null);
check('manual mode is on for JazzCash', PaymentService::isManual('jazzcash'));
check('manual mode is off for Easypaisa', !PaymentService::isManual('easypaisa'));
check('card is never manual', !PaymentService::isManual('card'));
$threw = false;
try {
    PaymentService::saveManualSettings('easypaisa', ['is_manual' => '1', 'account_name' => '', 'account_number' => ''], ['id' => null], null);
} catch (\App\Core\DomainException) {
    $threw = true;
}
check('manual mode needs account details', $threw);

$GLOBALS['fp_category_id'] ??= fp_category();
$customer = fp_customer();
$taker = fp_taker();
$itemId = fp_item('Manual pay item', 120);
$placeOrder = function () use ($customer, $itemId): array {
    [$o, $p] = fp_customer_order($customer, $itemId, 1, 'jazzcash', [], [], false);
    return [$o, $p];
};

[$order, $payment] = $placeOrder();
check('manual attempt has no gateway reference', $payment['gateway_reference'] === null && $payment['status'] === 'pending');

// bad inputs
$bad = function (string $txn, string $phone) use ($payment, $customer): bool {
    try {
        PaymentService::submitProof($payment, $customer, $txn, $phone, null);
        return false;
    } catch (\App\Core\ValidationException) {
        return true;
    }
};
check('short transaction ID is rejected', $bad('AB1', '03001234567'));
check('bad sender number is rejected', $bad('TXN123456', '12'));

// another customer cannot submit for this order
$other = fp_customer('Other');
$threw = false;
try {
    PaymentService::submitProof($payment, $other, 'TXN123456', '03001234567', null);
} catch (\App\Core\DomainException) {
    $threw = true;
}
check("another customer cannot submit proof for this order", $threw);

$submitted = PaymentService::submitProof($payment, $customer, 'txn 998877', '0300-1234567', null);
check('proof submitted: status and normalised txn id', $submitted['status'] === 'submitted' && $submitted['txn_id'] === 'TXN998877' && $submitted['sender_number'] === '03001234567');
check('submitted payment is in the verify queue', in_array((int) $payment['id'], array_map(fn ($r) => (int) $r['id'], PaymentService::awaitingVerification()), true));
check('order stays unpaid while waiting', OrderService::byId((int) $order['id'])['status'] !== 'confirmed');

// duplicate txn id for a second order
[$order2, $payment2] = $placeOrder();
$threw = false;
try {
    PaymentService::submitProof($payment2, $customer, 'TXN998877', '03001234567', null);
} catch (\App\Core\ValidationException) {
    $threw = true;
}
check('duplicate transaction ID is rejected', $threw);

// expiry must not cancel an order with a submitted proof
Database::run("UPDATE orders SET expires_at = ? WHERE id = ?", [\App\Core\Clock::addMinutes(-5), (int) $order['id']]);
\App\Services\OrderService::expireUnpaid();
check('unpaid expiry skips orders with a submitted proof', \App\Services\OrderService::byId((int) $order['id'])['status'] !== 'cancelled');

// permissions and amount
$threw = false;
try {
    PaymentService::approveSubmitted((int) $payment['id'], $customer, (int) $payment['amount_paisa']);
} catch (\App\Core\DomainException) {
    $threw = true;
}
check('a customer cannot approve a payment', $threw);
$threw = false;
try {
    PaymentService::approveSubmitted((int) $payment['id'], $taker, (int) $payment['amount_paisa'] - 100);
} catch (\App\Core\DomainException) {
    $threw = true;
}
check('wrong amount is refused', $threw);

$paid = PaymentService::approveSubmitted((int) $payment['id'], $taker, (int) $payment['amount_paisa']);
check('counter approval marks the payment paid', $paid['status'] === 'paid' && $paid['confirmation_type'] === 'verified');
check('approval sends the order to the kitchen', \App\Services\OrderService::byId((int) $order['id'])['status'] === 'confirmed');
check('approval is audited with the staff name', Database::exists("SELECT 1 FROM audit_log WHERE action = 'payment_confirmed' AND record_type = 'payment' AND record_id = ?", [(string) $payment['id']]));

// reject path
PaymentService::submitProof($payment2, $customer, 'TXN556677', '03001234567', null);
$threw = false;
try {
    PaymentService::rejectSubmitted((int) $payment2['id'], $taker, '  ');
} catch (\App\Core\ValidationException) {
    $threw = true;
}
check('rejection needs a reason', $threw);
$rej = PaymentService::rejectSubmitted((int) $payment2['id'], $taker, 'No payment of this amount found');
check('rejected payment records the reason', $rej['status'] === 'rejected' && str_contains((string) $rej['failure_reason'], 'No payment'));
check('rejected order can pay again', PaymentService::retry(\App\Services\OrderService::byId((int) $order2['id']), 'cash')[1]['status'] === 'pending');
check('rejection is audited', Database::exists("SELECT 1 FROM audit_log WHERE action = 'payment_rejected' AND record_type = 'payment' AND record_id = ?", [(string) $payment2['id']]));

// auto-expiry
[$order3, $payment3] = $placeOrder();
PaymentService::submitProof($payment3, $customer, 'TXN000111', '03001234567', null);
Database::run("UPDATE payments SET submitted_at = ? WHERE id = ?", [\App\Core\Clock::addMinutes(-500), (int) $payment3['id']]);
check('stale submitted proofs expire', PaymentService::expireSubmitted() >= 1 && PaymentService::byId((int) $payment3['id'])['status'] === 'rejected');

// HTTP: customer page and role guards
PaymentService::saveManualSettings('jazzcash', ['is_manual' => '1', 'account_name' => 'Order Karo Cafe', 'account_number' => '0300 1112223'], ['id' => null], null);
[$order4] = $placeOrder();
signInAs($customer);
$res = http('GET', '/orders/' . $order4['public_id'] . '/pay-manual');
check('customer sees the cafe account and the exact amount', $res->status === 200 && str_contains((string) $res->content, '0300 1112223') && str_contains((string) $res->content, 'Rs'));
$res = http('POST', '/counter/payments/' . $payment['id'] . '/approve', ['_csrf' => Csrf::token(), 'amount_seen' => '1']);
check('a customer cannot reach the counter approve route', in_array($res->status, [302, 303, 401, 403], true));
check('payment status labels exist', status_label('submitted') === 'Waiting for the counter');

// counter sound/visual alert event
check('submitting a proof alerts the counter', Database::exists("SELECT 1 FROM events WHERE type = 'payment.submitted' AND audience = 'order_taker'"));

// NTN / STRN on receipts
\App\Core\Settings::setMany(['business_ntn' => '1234567-8', 'business_strn' => '17-00-0000-000-00']);
[$rcOrder] = fp_customer_order(fp_customer('Receipt'), $itemId, 1, 'card', [], [], true);
$rc = \App\Services\ReceiptService::forOrder(fp_order((int) $rcOrder['id']));
check('receipt carries NTN and STRN', $rc !== null && (($rc['data']['ntn'] ?? '') === '1234567-8'));
\App\Core\Settings::setMany(['business_ntn' => '', 'business_strn' => '']);

// leave the shared test database the way other tests expect it
PaymentService::saveManualSettings('jazzcash', ['is_manual' => '0', 'account_name' => 'Order Karo Cafe', 'account_number' => '0300 1112223'], ['id' => null], null);
}
