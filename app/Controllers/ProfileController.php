<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Services\GoogleClient;
use App\Services\OtpService;
use App\Services\UserService;

/**
 * Own profile: change password, mobile number (with OTP) and details; link and unlink
 * Google; see and end active sessions (P1-AUTH-15, LOG-04, LOG-07).
 */
final class ProfileController extends Controller
{
    public function show(Request $request): Response
    {
        $user = Auth::user();
        $identities = Database::fetchAll('SELECT provider, email FROM user_identities WHERE user_id = ?', [(int) $user['id']]);
        $googleEmail = null;
        foreach ($identities as $identity) {
            if ($identity['provider'] === 'google') {
                $googleEmail = $identity['email'];
            }
        }
        $sessions = [];
        $currentKey = Session::key();
        foreach (UserService::sessionsOf((int) $user['id']) as $session) {
            $sessions[] = $session + ['is_current' => $session['id'] === $currentKey, 'device' => self::device($session['user_agent'])];
        }
        $isCustomer = ($user['role'] ?? '') === 'customer';
        $layout = $isCustomer ? 'customer' : (in_array($user['role'], ['order_taker', 'kitchen_staff'], true) ? 'staff' : 'plain');
        return $this->view('profile/show', [
            'user' => $user,
            'googleEmail' => $googleEmail,
            'googleEnabled' => GoogleClient::enabled(),
            'sessions' => $sessions,
            'maskedMobile' => \App\Core\Phone::mask($user['mobile_number']),
            'activeNav' => 'profile',
            'title' => 'Profile · Order Karo',
            'heroTitle' => __('Profile'),
            'heroSub' => (string) $user['full_name'],
            'screenTitle' => 'Profile',
            'walletBalance' => $isCustomer ? \App\Services\WalletService::balance((int) $user['id']) : null,
            'loyaltyPoints' => $isCustomer ? \App\Services\LoyaltyService::balance((int) $user['id']) : null,
            'unreadNotifications' => $isCustomer
                ? \App\Services\NotificationService::unreadCountForUser((int) $user['id']) : 0,
        ], $layout);
    }

    public function updateDetails(Request $request): Response
    {
        $user = Auth::user();
        $input = $request->only(['full_name', 'class_name', 'language']);
        $rules = ['full_name' => 'required|string|max:100'];
        if ($user['role'] === 'customer') {
            $rules['class_name'] = 'nullable|string|max:50';
            $rules['language'] = 'nullable|in:en,ur';
        }
        Validator::validate($input, $rules, ['full_name' => 'Full name']);
        Database::update('users', [
            'full_name' => trim((string) $input['full_name']),
            'class_name' => $user['role'] === 'customer' && $input['class_name'] !== null ? trim((string) $input['class_name']) : $user['class_name'],
            'language' => in_array($input['language'] ?? null, ['en', 'ur'], true) ? $input['language'] : $user['language'],
        ], ['id' => (int) $user['id']]);
        if (in_array($input['language'] ?? null, ['en', 'ur'], true)) {
            Session::put('language', $input['language']);
            \App\Core\I18n::setLocale($input['language']);
        }
        \App\Core\AuditLog::record('profile_updated', 'user', (int) $user['id'], ['full_name' => $user['full_name']], ['full_name' => $input['full_name']]);
        return $this->back($request, '/profile', 'Your details were saved.');
    }

    public function updatePassword(Request $request): Response
    {
        $user = Auth::user();
        $input = $request->only(['current_password', 'password', 'password_confirmation']);
        Validator::validate($input, [
            'current_password' => 'required|string|max:100',
            'password' => 'required|string|max:100',
            'password_confirmation' => 'required|string|max:100',
        ], ['current_password' => 'Current password', 'password' => 'New password', 'password_confirmation' => 'Repeat the new password']);
        if ($input['password'] !== $input['password_confirmation']) {
            throw new \App\Core\ValidationException(['password_confirmation' => 'The two passwords do not match.'], $input);
        }
        if (!password_verify((string) $input['current_password'], (string) $user['password_hash'])) {
            throw new \App\Core\ValidationException(['current_password' => 'That is not your current password.'], $input);
        }
        $identifier = $user['student_id'] ?? $user['username'] ?? $user['mobile_number'];
        if ($error = UserService::checkPasswordPolicy((string) $input['password'], (string) $identifier)) {
            throw new \App\Core\ValidationException(['password' => $error], $input);
        }
        Database::update('users', ['password_hash' => password_hash((string) $input['password'], PASSWORD_DEFAULT)], ['id' => (int) $user['id']]);
        \App\Core\AuditLog::record('password_changed', 'user', (int) $user['id'], null, ['context' => 'profile']);
        return $this->back($request, '/profile', 'Your password was changed. It works right away.');
    }

    /** Changing the mobile number needs the new number verified by OTP first (P1-AUTH-15). */
    public function requestMobileChange(Request $request): Response
    {
        $user = Auth::user();
        Validator::validate($request->only(['mobile_number']), ['mobile_number' => 'required|string|max:20'], ['mobile_number' => 'New mobile number']);
        $mobile = \App\Core\Phone::normalize((string) $request->input('mobile_number'));
        if ($mobile === null) {
            throw new \App\Core\ValidationException(['mobile_number' => 'Enter a valid mobile number, for example 0300 1234567.'], $request->only(['mobile_number']));
        }
        if ($mobile === $user['mobile_number']) {
            throw new \App\Core\ValidationException(['mobile_number' => 'That is already your number.'], $request->only(['mobile_number']));
        }
        if (Database::exists('SELECT 1 FROM users WHERE mobile_number = ?', [$mobile])) {
            throw new \App\Core\ValidationException(['mobile_number' => 'That number already belongs to another account.'], $request->only(['mobile_number']));
        }
        OtpService::issue(OtpService::PURPOSE_MOBILE_CHANGE, $mobile, (int) $user['id']);
        Session::put('pending_mobile', $mobile);
        return $this->redirect('/profile/mobile/verify');
    }

    public function mobileVerifyForm(Request $request): Response
    {
        $mobile = (string) Session::get('pending_mobile', '');
        if ($mobile === '') {
            return $this->redirect('/profile');
        }
        $user = Auth::user();
        $isCustomer = ($user['role'] ?? '') === 'customer';
        return $this->view('profile/mobile-verify', [
            'masked' => \App\Core\Phone::mask($mobile),
            'resendIn' => OtpService::resendWait(OtpService::PURPOSE_MOBILE_CHANGE, $mobile),
            'expiresIn' => OtpService::expiresWait(OtpService::PURPOSE_MOBILE_CHANGE, $mobile),
            'activeNav' => 'profile',
            'title' => 'Verify mobile · Order Karo',
            'heroTitle' => __('Verify your new number'),
            'heroSub' => '',
            'screenTitle' => 'Verify mobile',
        ], $isCustomer ? 'customer' : 'plain');
    }

    public function verifyMobileChange(Request $request): Response
    {
        $user = Auth::user();
        $mobile = (string) Session::get('pending_mobile', '');
        if ($mobile === '') {
            return $this->redirect('/profile');
        }
        Validator::validate($request->only(['code']), ['code' => 'required|digits:6'], ['code' => 'Code']);
        OtpService::verify(OtpService::PURPOSE_MOBILE_CHANGE, $mobile, (string) $request->input('code'));
        Database::update('users', ['mobile_number' => $mobile, 'mobile_verified_at' => now_utc()], ['id' => (int) $user['id']]);
        Session::forget('pending_mobile');
        \App\Core\AuditLog::record('mobile_changed', 'user', (int) $user['id'], ['mobile' => \App\Core\Phone::mask($user['mobile_number'])], ['mobile' => \App\Core\Phone::mask($mobile)]);
        return $this->redirect('/profile', 'Your mobile number was updated. Codes now go to the new number.');
    }

    public function resendMobileChange(Request $request): Response
    {
        $user = Auth::user();
        $mobile = (string) Session::get('pending_mobile', '');
        if ($mobile === '') {
            return $this->redirect('/profile');
        }
        OtpService::issue(OtpService::PURPOSE_MOBILE_CHANGE, $mobile, (int) $user['id']);
        return $this->redirect('/profile/mobile/verify');
    }

    public function linkGoogle(Request $request): Response
    {
        $user = Auth::user();
        if (!GoogleClient::enabled()) {
            throw new \App\Core\DomainException('Google sign-in is not configured for this cafe yet.');
        }
        // A pending profile holds the account to link after the OAuth round trip.
        Session::put('google_link_user_id', (int) $user['id']);
        return Response::redirect(GoogleClient::authUrl('link'));
    }

    public function unlinkGoogle(Request $request): Response
    {
        $user = Auth::user();
        if (!Database::exists('SELECT 1 FROM users WHERE id = ? AND password_hash IS NOT NULL', [(int) $user['id']])) {
            throw new \App\Core\DomainException('Set a password first, so you can still sign in.');
        }
        GoogleClient::unlink((int) $user['id']);
        return $this->back($request, '/profile', 'Your Google account is no longer linked.');
    }

    public function endSession(Request $request, string $id): Response
    {
        UserService::endSession(Auth::id(), $id);
        $current = $id === Session::key();
        if ($current) {
            UserService::signOut();
            return $this->redirect('/sign-in', 'That session was ended.');
        }
        return $this->back($request, '/profile', 'The session was ended. Its next request will be refused.');
    }

    public function endOtherSessions(Request $request): Response
    {
        $count = UserService::endOtherSessions(Auth::id());
        return $this->back($request, '/profile', $count . ' other session' . ($count === 1 ? '' : 's') . ' ended.');
    }

    private static function device(?string $userAgent): string
    {
        $ua = strtolower((string) $userAgent);
        return match (true) {
            str_contains($ua, 'iphone') || str_contains($ua, 'android') => 'Phone',
            str_contains($ua, 'ipad') || str_contains($ua, 'tablet') => 'Tablet',
            default => 'PC',
        };
    }
}
