<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Events;
use App\Core\Request;
use App\Core\Response;

/**
 * The live event feed every signed-in screen polls (P1-ORD-07, prepared for P2-RT).
 * GET /api/live?since=<last id> returns events after that id that the caller may see.
 */
final class LiveController extends Controller
{
    public function poll(Request $request): Response
    {
        // Default limit is 240 calls/minute per account: normal 2-second
        // polling is 30/minute, well inside it (P2-SYS-02).
        $user = Auth::user();
        \App\Services\RateLimitService::apiCall(
            $user === null ? null : (int) $user['id'],
            $request->ip()
        );
        $cursor = (int) $request->query('since', 0);
        $result = Events::since($cursor, Auth::user());
        return $this->json($result);
    }
}
