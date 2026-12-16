<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\HttpException;
use App\Core\I18n;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\Storage\Storage;
use App\Services\Storage\StorageDriver;

/**
 * Manual JazzCash / Easypaisa payments (Phase 4). The customer pays the cafe account and sends
 * the transaction ID; the counter (or an admin) checks the money arrived and approves or rejects.
 */
final class ManualPaymentController extends Controller
{
    /** Customer: account details, exact amount and the transaction form. */
    public function show(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        [$order, $payment] = $this->ownedOrderAndPayment($user, $token);
        $method = (string) $payment['method'];
        return $this->view('customer/pay-manual', [
            'title' => 'Pay by ' . payment_method_label($method) . ' · Order Karo',
            'heroTitle' => __('Pay by') . ' ' . payment_method_label($method),
            'heroSub' => 'Order ' . $order['number'],
            'order' => $order,
            'payment' => $payment,
            'details' => PaymentService::manualDetails($method),
            'locale' => I18n::locale(),
        ]);
    }

    public function submit(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        [, $payment] = $this->ownedOrderAndPayment($user, $token);
        try {
            PaymentService::submitProof(
                $payment, $user,
                (string) $request->input('txn_id', ''),
                (string) $request->input('sender_number', ''),
                $request->file('screenshot')
            );
        } catch (\App\Core\ValidationException $e) {
            return $this->invalid($request, $e);
        }
        return $this->redirect('/orders/' . $token, 'Thank you. The counter is checking your payment and will confirm it shortly.');
    }

    /** Cafe QR code image for a method (public bucket, so a plain redirect-free read). */
    public function qr(Request $request, string $method): Response
    {
        Auth::require(['customer', 'order_taker', 'admin']);
        $details = PaymentService::manualDetails($method);
        if ($details['qr_key'] === '') {
            throw new HttpException(404);
        }
        return $this->serve(StorageDriver::PRIVATE, $details['qr_key']);
    }

    /** Staff: the customer's screenshot. */
    public function proof(Request $request, string $id): Response
    {
        Auth::require(['order_taker', 'admin']);
        $payment = Database::fetch('SELECT proof_key FROM payments WHERE id = ?', [(int) $id]);
        if ($payment === null || empty($payment['proof_key'])) {
            throw new HttpException(404);
        }
        return $this->serve(StorageDriver::PRIVATE, (string) $payment['proof_key']);
    }

    public function approve(Request $request, string $id): Response
    {
        $actor = Auth::require(['order_taker', 'admin']);
        $amount = Money::toPaisa((string) $request->input('amount_seen', '0'));
        $payment = PaymentService::approveSubmitted((int) $id, $actor, $amount);
        return $this->redirect($this->home($request), 'Payment approved. The order goes to the kitchen.');
    }

    public function reject(Request $request, string $id): Response
    {
        $actor = Auth::require(['order_taker', 'admin']);
        try {
            PaymentService::rejectSubmitted((int) $id, $actor, (string) $request->input('reason', ''));
        } catch (\App\Core\ValidationException $e) {
            return $this->redirect($this->home($request), 'Give the customer a reason before rejecting.', 'error');
        }
        return $this->redirect($this->home($request), 'Payment rejected. The customer was told why and can try again.');
    }

    private function home(Request $request): string
    {
        return ($actor = Auth::user()) !== null && ($actor['role'] ?? '') === 'admin' ? '/admin/payments' : '/counter';
    }

    private function serve(string $visibility, string $key): Response
    {
        $driver = Storage::driver();
        $signed = $driver->url($visibility, $key, 60);
        if ($signed !== null) {
            return Response::redirect($signed);
        }
        $bytes = $driver->read($visibility, $key);
        if ($bytes === null) {
            throw new HttpException(404);
        }
        $type = match (strtolower(pathinfo($key, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
        return new Response($bytes, 200, [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The order must be the customer's, unpaid, with an open manual attempt. */
    private function ownedOrderAndPayment(array $user, string $token): array
    {
        $order = OrderService::byPublicId($token);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $user['id']) {
            $this->notFound('That order does not exist.');
        }
        $payment = Database::fetch(
            "SELECT * FROM payments WHERE order_id = ? AND status IN ('pending', 'submitted') ORDER BY id DESC LIMIT 1",
            [(int) $order['id']]
        );
        if ($payment === null || !PaymentService::isManual((string) $payment['method'])
            || !in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
            throw new DomainException('There is nothing to pay for this order right now.');
        }
        return [$order, $payment];
    }
}
