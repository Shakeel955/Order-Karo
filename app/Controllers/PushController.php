<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\PushService;

/** Phone alerts (Web Push): the browser sends its subscription here after the customer taps Turn on. */
final class PushController extends Controller
{
    public function subscribe(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $sub = (array) $request->input('subscription', []);
        PushService::subscribe(
            (int) $user['id'],
            (string) ($sub['endpoint'] ?? ''),
            (string) ($sub['keys']['p256dh'] ?? ''),
            (string) ($sub['keys']['auth'] ?? '')
        );
        return $this->json(['ok' => true]);
    }

    public function unsubscribe(Request $request): Response
    {
        $user = Auth::require(['customer']);
        PushService::unsubscribe((int) $user['id'], (string) $request->input('endpoint', ''));
        return $this->json(['ok' => true]);
    }
}
