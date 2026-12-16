<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\QrCode;
use App\Services\RateLimitService;
use App\Services\TotpService;
use App\Services\TwoFactorService;
use App\Services\UserService;

/** Second step at sign-in, and the profile page that turns two-factor on or off. */
final class TwoFactorController extends Controller
{
    // ---------- Second step at sign-in ----------

    public function challengeForm(Request $request): Response
    {
        if (!Auth::twoFactorPending()) {
            return $this->redirect('/sign-in');
        }
        return $this->view('auth/two-factor');
    }

    public function challenge(Request $request): Response
    {
        if (!Auth::twoFactorPending()) {
            return $this->redirect('/sign-in');
        }
        $userId = (int) Session::get('user_id', 0);
        RateLimitService::signInAttempt($request->ip(), 'two-factor-' . $userId);
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [$userId]);
        if ($user === null || !TwoFactorService::verifyLogin($user, (string) $request->input('code', ''))) {
            throw new DomainException('That code is not right. Try again, or use a recovery code.');
        }
        Session::put('twofa_ok', true);
        AuditLog::record('two_factor_verified', 'user', $userId, null, null, ['id' => $userId, 'name' => (string) $user['full_name'], 'role' => (string) $user['role']]);
        $next = (string) Session::get('after_sign_in', '');
        Session::forget('after_sign_in');
        $safe = $next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//') && $user['role'] === 'customer';
        return $this->redirect($safe ? $next : Auth::home((string) $user['role']));
    }

    public function cancel(Request $request): Response
    {
        UserService::signOut();
        Auth::logout();
        return $this->redirect('/sign-in', 'Sign-in cancelled.');
    }

    // ---------- Profile: set up, turn off ----------

    public function show(Request $request): Response
    {
        $user = Auth::user();
        if (TwoFactorService::isEnabled($user)) {
            return $this->page(['enabled' => true, 'remaining' => TwoFactorService::recoveryRemaining((int) $user['id'])]);
        }
        $secret = (string) Session::get('totp_setup_secret', '');
        if ($secret === '') {
            $secret = TotpService::newSecret();
            Session::put('totp_setup_secret', $secret);
        }
        $uri = TotpService::uri((string) ($user['username'] ?? $user['student_id'] ?? $user['full_name']), $secret);
        return $this->page(['enabled' => false, 'secret' => $secret, 'qr' => QrCode::svg($uri, 200)]);
    }

    public function enable(Request $request): Response
    {
        $user = Auth::user();
        $secret = (string) Session::get('totp_setup_secret', '');
        if ($secret === '') {
            return $this->redirect('/profile/two-factor');
        }
        RateLimitService::signInAttempt($request->ip(), 'two-factor-setup-' . $user['id']);
        $codes = TwoFactorService::enable((int) $user['id'], $secret, (string) $request->input('code', ''));
        Session::forget('totp_setup_secret');
        Session::put('twofa_ok', true);
        return $this->page(['enabled' => true, 'recoveryCodes' => $codes, 'remaining' => count($codes)]);
    }

    public function disable(Request $request): Response
    {
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) Auth::id()]);
        RateLimitService::signInAttempt($request->ip(), 'two-factor-off-' . $user['id']);
        if (!password_verify((string) $request->input('password', ''), (string) $user['password_hash'])
            || !TwoFactorService::verifyLogin($user, (string) $request->input('code', ''))) {
            throw new DomainException('Password or code is not right. Two-step verification stays on.');
        }
        TwoFactorService::disable((int) $user['id']);
        return $this->redirect('/profile/two-factor', 'Two-step verification is off.');
    }

    private function page(array $data): Response
    {
        $role = (string) (Auth::user()['role'] ?? '');
        $layout = $role === 'customer' ? 'customer' : (in_array($role, ['order_taker', 'kitchen_staff'], true) ? 'staff' : 'plain');
        return $this->view('profile/two-factor', $data, $layout);
    }
}
