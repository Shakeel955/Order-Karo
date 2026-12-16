<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\FirstRunService;
use App\Services\RateLimitService;

/** One-time setup page: creates the first real admin and switches demo accounts off. */
final class FirstRunController extends Controller
{
    public function form(Request $request): Response
    {
        if (!FirstRunService::available()) {
            throw new HttpException(404);
        }
        return $this->view('auth/first-run');
    }

    public function create(Request $request): Response
    {
        if (!FirstRunService::available()) {
            throw new HttpException(404);
        }
        RateLimitService::signInAttempt($request->ip(), 'first-run');
        FirstRunService::createAdmin(
            (string) $request->input('setup_token', ''),
            trim((string) $request->input('username', '')),
            (string) $request->input('full_name', ''),
            (string) $request->input('password', '')
        );
        return $this->redirect('/sign-in', 'Admin created. Demo accounts are switched off. You can sign in now.');
    }
}
