<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\JobService;
use App\Services\RateLimitService;

/** Door for the free external scheduler: GET /internal/jobs/run with "Authorization: Bearer <JOB_TOKEN>". */
final class JobsController extends Controller
{
    public function run(Request $request): Response
    {
        if (JobService::token() === '') {
            throw new HttpException(404); // not configured: the door does not exist
        }
        RateLimitService::hit('jobs:ip:' . $request->ip(), 60, 60);
        $header = (string) ($request->header('Authorization') ?? '');
        $provided = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : (string) $request->query('token', '');
        if (!JobService::tokenOk($provided)) {
            RateLimitService::hit('jobs:bad:' . $request->ip(), 10, 600);
            return $this->json(['ok' => false, 'error' => 'unauthorised'], 401); // a plain 401, not a sign-in redirect
        }
        $outcome = JobService::run('scheduler');
        return $this->json(['ok' => $outcome['ran'] || ($outcome['reason'] ?? '') === 'Another run is still in progress.'] + $outcome);
    }
}
