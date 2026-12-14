<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\DomainException;
use App\Core\Request;
use App\Core\Response;
use App\Services\PaymentService;

/**
 * Server-to-server payment notifications (P1-PAY-05). No session, no CSRF: the
 * HMAC signature in the X-Signature header is the authentication, and processing
 * is idempotent, so a gateway retry is safe.
 */
final class PaymentWebhookController extends Controller
{
    public function handle(Request $request, string $gateway): Response
    {
        $payload = [
            'reference' => (string) $request->input('reference', ''),
            'status' => (string) $request->input('status', ''),
            'amount_paisa' => (int) $request->input('amount_paisa', -1),
        ];
        if ($request->input('simulate_result') !== null) {
            $payload['simulate_result'] = (string) $request->input('simulate_result');
        }
        $signature = (string) ($request->header('X-Signature') ?? $request->input('signature', ''));
        try {
            $result = PaymentService::handleGatewayCallback($payload, $signature);
        } catch (DomainException $e) {
            return $this->json(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        return $this->json($result);
    }
}
