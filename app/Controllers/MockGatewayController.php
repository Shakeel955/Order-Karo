<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\PaymentService;

/**
 * The mock gateway for card, JazzCash and Easypaisa, including wallet
 * top-ups. It behaves like a real one — a hosted pay page, a return redirect,
 * and a signed server-to-server callback — and can simulate a timeout that
 * leaves the payment pending verification. No card details are asked for.
 */
final class MockGatewayController extends Controller
{
    public function show(Request $request, string $reference): Response
    {
        if ((string) \App\Core\Env::get('APP_ENV', 'development') === 'production') {
            $this->notFound('That payment gateway is unavailable.');
        }
        $attempt = self::attempt($reference);
        if ($attempt === null) {
            $this->notFound('That payment does not exist.');
        }
        return $this->view('gateway/mock', [
            'title' => 'Pay · Mock gateway',
            'attempt' => $attempt,
        ], 'plain');
    }

    public function decide(Request $request, string $reference): Response
    {
        if ((string) \App\Core\Env::get('APP_ENV', 'development') === 'production') {
            $this->notFound('That payment gateway is unavailable.');
        }
        $attempt = self::attempt($reference);
        if ($attempt === null) {
            $this->notFound('That payment does not exist.');
        }
        $decision = (string) $request->input('decision', '');
        if (!in_array($decision, ['paid', 'failed', 'abandoned', 'timeout_paid', 'timeout_failed'], true)) {
            return $this->back($request, '/gateway/mock/pay/' . $reference, 'Choose Pay or Cancel.', 'error');
        }
        if ($decision !== 'abandoned' && in_array($attempt['status'], ['pending', 'pending_verification'], true)) {
            // Exactly like a real gateway: the result arrives as a signed
            // callback, and that callback — not this page — confirms it.
            $payload = [
                'reference' => $reference,
                'status' => match ($decision) {
                    'timeout_paid', 'timeout_failed' => 'timeout',
                    default => $decision,
                },
                'amount_paisa' => (int) $attempt['amount_paisa'],
            ];
            if (str_starts_with($decision, 'timeout_')) {
                $payload['simulate_result'] = $decision === 'timeout_paid' ? 'paid' : 'failed';
            }
            PaymentService::handleGatewayCallback($payload, PaymentService::signCallback($payload));
        }
        return $this->redirect('/payments/return?reference=' . rawurlencode($reference));
    }

    /**
     * PaymentService::gatewayAttempt() joins orders, so wallet top-ups
     * (order_id is null) need this left-join lookup.
     */
    private static function attempt(string $reference): ?array
    {
        return Database::fetch(
            'SELECT p.*, o.number, o.public_id AS order_public_id, o.customer_name,
                    o.status AS order_status, u.full_name AS wallet_user_name
             FROM payments p
             LEFT JOIN orders o ON o.id = p.order_id
             LEFT JOIN users u ON u.id = p.wallet_user_id
             WHERE p.gateway_reference = ? ORDER BY p.id DESC LIMIT 1',
            [$reference]
        );
    }
}
