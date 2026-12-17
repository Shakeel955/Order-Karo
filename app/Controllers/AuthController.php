<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\App;
use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Logger;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Services\GoogleClient;
use App\Services\OtpService;
use App\Services\PasswordResetService;
use App\Services\RateLimitService;
use App\Services\SignUpService;
use App\Services\UserService;

/**
 * Sign in, sign up, verify, forgot password, change password (P1-AUTH-01, 05, 08 to 13, LOG-01 to 04).
 */
final class AuthController extends Controller
{
    // ---------- Sign in ----------

    public function signIn(Request $request): Response
    {
        $this->applyLanguageParam($request);
        $next = (string) $request->query('next', '');
        if ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//')) {
            Session::put('after_sign_in', $next);
        }
        return $this->view('auth/sign-in', [
            'otpEnabled' => $this->otpEnabled(),
            'googleEnabled' => GoogleClient::enabled() && $this->methodEnabled('google'),
        ]);
    }

    public function attemptSignIn(Request $request): Response
    {
        RateLimitService::signInAttempt($request->ip(), (string) $request->input('identifier', ''));
        Validator::validate($request->only(['identifier', 'password']), [
            'identifier' => 'required|string|max:190',
            'password' => 'required|string|max:100',
        ], ['identifier' => 'Student ID, username or mobile number']);

        $identifier = (string) $request->input('identifier');
        $user = UserService::attemptPassword($identifier, (string) $request->input('password'));
        // Mobile + password is its own switchable method and needs a verified mobile (LOG-02/05).
        $isMobile = \App\Core\Phone::normalize($identifier) !== null
            && (string) ($user['mobile_number'] ?? '') === \App\Core\Phone::normalize($identifier);
        if ($isMobile) {
            if ($user['mobile_verified_at'] === null) {
                throw new DomainException('That mobile number is not verified yet, so it cannot be used to sign in. Type your username (staff) or student ID (students) in the first box instead.');
            }
            $this->assertMethodAllowed($user, 'mobile_password');
        } else {
            $this->assertMethodAllowed($user, 'id_password');
        }

        // A user whose Admin-created password was reset must set a new one first (P1-AUTH-05).
        if ((int) $user['must_change_password'] === 1) {
            Session::put('pending_user_id', (int) $user['id']);
            Session::flash('toast', ['type' => 'info', 'message' => 'Set a new password to finish signing in.']);
            return $this->redirect('/change-password');
        }
        if ((string) $user['approval_status'] === 'pending') {
            throw new DomainException('Your account is waiting for Admin approval. You will be able to sign in once it is approved.');
        }

        UserService::completeLogin($user);
        $this->handOverGuestCart((int) $user['id']);
        return $this->redirect($this->afterSignIn($user));
    }

    /** Where to land after sign-in: the page that sent them here, else their home. */
    private function afterSignIn(array $user): string
    {
        $next = (string) Session::get('after_sign_in', '');
        Session::forget('after_sign_in');
        if ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//')
            && $user['role'] === 'customer') {
            return $next;
        }
        return Auth::home((string) $user['role']);
    }

    // ---------- Sign in with a one-time code (LOG-03) ----------

    public function otpForm(Request $request): Response
    {
        $this->applyLanguageParam($request);
        $mobile = (string) Session::get('otp_signin_mobile', '');
        return $this->view('auth/sign-in-otp', [
            'masked' => (string) Session::get('otp_signin_mobile_masked', ''),
            'resendIn' => $mobile === '' ? 0 : OtpService::resendWait(OtpService::PURPOSE_SIGNIN, $mobile),
            'expiresIn' => $mobile === '' ? 0 : OtpService::expiresWait(OtpService::PURPOSE_SIGNIN, $mobile),
            'developmentCode' => (string) Session::get('otp_signin_development_code', ''),
        ]);
    }

    public function requestOtp(Request $request): Response
    {
        RateLimitService::signInAttempt($request->ip(), (string) $request->input('identifier', ''));
        Validator::validate($request->only(['identifier']), ['identifier' => 'required|string|max:100'], ['identifier' => 'Mobile number']);
        $mobile = \App\Core\Phone::normalize((string) $request->input('identifier'));
        if ($mobile === null) {
            throw new DomainException('Enter a valid mobile number, for example 0300 1234567.');
        }
        $user = Database::fetch('SELECT * FROM users WHERE mobile_number = ?', [$mobile]);
        // One message whether or not the number is known, so the page cannot be used to probe accounts.
        if ($user !== null && (int) $user['is_active'] === 1 && $user['mobile_verified_at'] !== null && $this->methodEnabled('mobile_otp') && $this->userAllows($user, 'mobile_otp')) {
            $otp = OtpService::issue(OtpService::PURPOSE_SIGNIN, $mobile, (int) $user['id']);
            Session::put('otp_signin_user_id', (int) $user['id']);
            if (!empty($otp['development_code'])) {
                Session::put('otp_signin_development_code', (string) $otp['development_code']);
            }
        }
        Session::put('otp_signin_mobile', $mobile);
        Session::put('otp_signin_mobile_masked', \App\Core\Phone::mask($mobile));
        return $this->redirect('/sign-in/otp');
    }

    public function resendSignInOtp(Request $request): Response
    {
        $mobile = (string) Session::get('otp_signin_mobile', '');
        $userId = (int) Session::get('otp_signin_user_id', 0);
        if ($mobile === '' || $userId === 0) {
            return $this->redirect('/sign-in');
        }
        try {
            $otp = OtpService::issue(OtpService::PURPOSE_SIGNIN, $mobile, $userId);
            if (!empty($otp['development_code'])) {
                Session::put('otp_signin_development_code', (string) $otp['development_code']);
            }
            Session::flash('toast', ['type' => 'success', 'message' => 'A new code was sent.']);
        } catch (DomainException $e) {
            Session::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);
        }
        return $this->redirect('/sign-in/otp');
    }

    public function verifyOtp(Request $request): Response
    {
        RateLimitService::signInAttempt($request->ip(), (string) Session::get('otp_signin_mobile_masked', ''));
        Validator::validate($request->only(['code']), ['code' => 'required|digits:6'], ['code' => 'Code']);
        $userId = (int) Session::get('otp_signin_user_id', 0);
        $mobile = (string) Session::get('otp_signin_mobile_masked', '');
        if ($userId === 0) {
            throw new DomainException('The sign-in request has expired. Start again from the sign-in page.');
        }
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [$userId]);
        // The stored masked number is checked against the account, so a stale session id cannot sign in.
        if ($user === null || $mobile !== \App\Core\Phone::mask((string) $user['mobile_number'])) {
            Session::forget('otp_signin_user_id');
            throw new DomainException('The sign-in request has expired. Start again from the sign-in page.');
        }
        if (!(int) $user['is_active'] || (int) ($user['is_blocked'] ?? 0)) {
            throw new DomainException('Those details do not match an account. Check them and try again.');
        }
        OtpService::verify(OtpService::PURPOSE_SIGNIN, (string) $user['mobile_number'], (string) $request->input('code'));
        Session::forget('otp_signin_user_id');
        Session::forget('otp_signin_mobile');
        Session::forget('otp_signin_mobile_masked');
        AuditLog::record('sign_in', 'user', $userId, null, ['method' => 'otp']);

        if ((int) $user['must_change_password'] === 1) {
            Session::put('pending_user_id', (int) $user['id']);
            return $this->redirect('/change-password');
        }
        UserService::completeLogin($user);
        $this->handOverGuestCart($userId);
        return $this->redirect($this->afterSignIn($user));
    }

    // ---------- Sign up (P1-AUTH-09) ----------

    public function signUp(Request $request): Response
    {
        $this->applyLanguageParam($request);
        return $this->view('auth/sign-up', ['googleEnabled' => GoogleClient::enabled()]);
    }

    public function attemptSignUp(Request $request): Response
    {
        RateLimitService::signInAttempt($request->ip(), (string) $request->input('mobile_number', $request->input('student_id', '')));
        $input = $request->only(['full_name', 'class_name', 'student_id', 'mobile_number', 'email', 'password']);
        $result = SignUpService::start($input);
        Session::put('signup_request_id', $result['request_id']);
        Session::put('signup_mobile', \App\Core\Phone::normalize((string) ($input['mobile_number'] ?? '')));
        Session::put('signup_email', mb_strtolower(trim((string) ($input['email'] ?? ''))));
        if (!empty($result['otp']['development_code'])) {
            Session::put('signup_development_code', (string) $result['otp']['development_code']);
        }
        return $this->redirect('/sign-up/verify');
    }

    public function signUpVerifyForm(Request $request): Response
    {
        $email = (string) Session::get('signup_email', '');
        $mobile = (string) Session::get('signup_mobile', '');
        if ($email === '' && $mobile === '') {
            return $this->redirect('/sign-up');
        }
        return $this->view('auth/sign-up-verify', [
            'requestId' => (int) Session::get('signup_request_id', 0),
            'masked' => $email !== '' ? $email : \App\Core\Phone::mask($mobile),
            'resendIn' => $email !== ''
                ? OtpService::emailResendWait(OtpService::PURPOSE_SIGNUP, $email)
                : OtpService::resendWait(OtpService::PURPOSE_SIGNUP, $mobile),
            'expiresIn' => $email !== ''
                ? OtpService::emailExpiresWait(OtpService::PURPOSE_SIGNUP, $email)
                : OtpService::expiresWait(OtpService::PURPOSE_SIGNUP, $mobile),
            'developmentCode' => (string) Session::get('signup_development_code', ''),
        ]);
    }

    public function signUpVerify(Request $request): Response
    {
        $signupIdentity = (string) (Session::get('signup_email') ?: Session::get('signup_mobile', ''));
        RateLimitService::signInAttempt($request->ip(), $signupIdentity);
        Validator::validate($request->only(['code']), ['code' => 'required|digits:6'], ['code' => 'Code']);
        $requestId = (int) Session::get('signup_request_id', 0);
        if ($requestId === 0) {
            throw new DomainException('The sign-up request has expired. Please start again.');
        }
        $userId = SignUpService::complete($requestId, (string) $request->input('code'));
        Session::forget('signup_request_id');
        Session::forget('signup_mobile');
        Session::forget('signup_email');
        Session::forget('signup_development_code');

        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [$userId]);
        $googleProfile = Session::get('google_signup_profile');
        Session::forget('google_signup_profile');
        if (is_array($googleProfile) && !empty($googleProfile['sub'])) {
            try {
                GoogleClient::link($userId, (string) $googleProfile['sub'], (string) ($googleProfile['email'] ?? ''));
            } catch (\Throwable) {
                // Already linked elsewhere: the account still works with its password.
            }
        }
        if ((string) $user['approval_status'] === 'pending') {
            Session::flash('toast', ['type' => 'success', 'message' => 'Your account was created and is waiting for Admin approval.']);
            return $this->redirect('/waiting-for-approval');
        }
        UserService::completeLogin($user);
        $this->handOverGuestCart($userId);
        Session::flash('toast', ['type' => 'success', 'message' => 'Welcome to Order Karo! Your account is ready.']);
        return $this->redirect('/home');
    }

    public function signUpResend(Request $request): Response
    {
        $signupIdentity = (string) (Session::get('signup_email') ?: Session::get('signup_mobile', ''));
        RateLimitService::signInAttempt($request->ip(), $signupIdentity);
        $email = (string) Session::get('signup_email', '');
        $mobile = (string) Session::get('signup_mobile', '');
        $requestId = (int) Session::get('signup_request_id', 0);
        if (($email === '' && $mobile === '') || $requestId === 0) {
            return $this->redirect('/sign-up');
        }
        $otp = $email !== ''
            ? OtpService::issueEmail(OtpService::PURPOSE_SIGNUP, $email, null, $requestId)
            : OtpService::issue(OtpService::PURPOSE_SIGNUP, $mobile, null, $requestId);
        if (!empty($otp['development_code'])) {
            Session::put('signup_development_code', (string) $otp['development_code']);
        }
        return $this->redirect('/sign-up/verify');
    }

    public function waiting(Request $request): Response
    {
        $user = Auth::user();
        if ($user !== null && $user['approval_status'] !== 'pending') {
            return $this->redirect(Auth::home((string) $user['role']));
        }
        return $this->view('auth/waiting-approval');
    }

    // ---------- Forgot password (P1-AUTH-11) ----------

    public function forgot(Request $request): Response
    {
        $this->applyLanguageParam($request);
        return $this->view('auth/forgot-password');
    }

    public function attemptForgot(Request $request): Response
    {
        RateLimitService::signInAttempt($request->ip(), (string) $request->input('identifier', ''));
        Validator::validate($request->only(['method', 'identifier']), [
            'method' => 'required|in:email_otp,mobile_otp,google,student_id_otp',
            'identifier' => 'required|string|max:100',
        ]);
        if ((string) $request->input('method') === 'google') {
            if (!GoogleClient::enabled() || !$this->methodEnabled('google')) {
                throw new DomainException('Google verification is not available. Use a code instead.');
            }
            return Response::redirect(GoogleClient::authUrl('reset'));
        }
        $result = PasswordResetService::request((string) $request->input('method'), (string) $request->input('identifier'));
        if (!$result['sent']) {
            // The same next step either way, so the page reveals nothing about accounts.
            return $this->view('auth/forgot-verify', ['token' => '', 'masked' => '', 'method' => (string) $request->input('method'), 'sent' => false, 'resendIn' => 0]);
        }
        return $this->view('auth/forgot-verify', [
            'token' => (string) $result['token'],
            'masked' => (string) ($result['email'] ?? $result['mobile'] ?? ''),
            'method' => (string) ($result['method'] ?? 'mobile_otp'),
            'sent' => true,
            'resendIn' => (int) ($result['resend_in'] ?? 0),
            'expiresIn' => (int) ($result['expires_in'] ?? 0),
            'developmentCode' => (string) ($result['development_code'] ?? ''),
            'identifier' => (string) $request->input('identifier'),
        ]);
    }

    public function forgotVerifyForm(Request $request): Response
    {
        return $this->redirect('/forgot-password');
    }

    public function forgotVerify(Request $request): Response
    {
        RateLimitService::signInAttempt($request->ip(), (string) $request->input('token', ''));
        Validator::validate($request->only(['token', 'code']), [
            'token' => 'required|string|max:64',
            'code' => 'required|digits:6',
        ]);
        $result = PasswordResetService::verify((string) $request->input('token'), (string) $request->input('code'));
        return $this->view('auth/reset-password', ['resetId' => $result['reset_id'], 'token' => $result['token']]);
    }

    public function forgotResend(Request $request): Response
    {
        RateLimitService::signInAttempt($request->ip(), (string) $request->input('identifier', ''));
        Validator::validate($request->only(['method', 'identifier']), [
            'method' => 'required|in:email_otp,mobile_otp,google,student_id_otp',
            'identifier' => 'required|string|max:100',
        ]);
        $result = PasswordResetService::request((string) $request->input('method'), (string) $request->input('identifier'));
        if (!$result['sent']) {
            return $this->view('auth/forgot-verify', ['token' => '', 'masked' => '', 'method' => (string) $request->input('method'), 'sent' => false, 'resendIn' => 0, 'expiresIn' => 0]);
        }
        return $this->view('auth/forgot-verify', [
            'token' => (string) $result['token'],
            'masked' => (string) ($result['email'] ?? $result['mobile'] ?? ''),
            'method' => (string) ($result['method'] ?? 'mobile_otp'),
            'sent' => true,
            'resendIn' => (int) ($result['resend_in'] ?? 0),
            'expiresIn' => (int) ($result['expires_in'] ?? 0),
            'developmentCode' => (string) ($result['development_code'] ?? ''),
            'identifier' => (string) $request->input('identifier'),
        ]);
    }

    public function resetForm(Request $request): Response
    {
        return $this->view('auth/reset-password', ['resetId' => null, 'token' => (string) $request->query('token', '')]);
    }

    public function reset(Request $request): Response
    {
        RateLimitService::signInAttempt($request->ip(), (string) $request->input('token', ''));
        $input = $request->only(['token', 'password', 'password_confirmation']);
        Validator::validate($input, [
            'token' => 'required|string|max:64',
            'password' => 'required|string|max:100',
            'password_confirmation' => 'required|string|max:100',
        ], ['password' => 'New password', 'password_confirmation' => 'Repeat the new password']);
        if ($input['password'] !== $input['password_confirmation']) {
            throw new \App\Core\ValidationException(['password_confirmation' => 'The two passwords do not match.'], $input);
        }
        PasswordResetService::reset((string) $input['token'], (string) $input['password']);
        Session::flash('toast', ['type' => 'success', 'message' => 'Your password was changed. Sign in with the new one.']);
        return $this->redirect('/sign-in');
    }

    // ---------- Google (LOG-04) ----------

    public function google(Request $request): Response
    {
        if (!GoogleClient::enabled()) {
            throw new DomainException('Google sign-in is not configured for this cafe yet.');
        }
        if (!$this->methodEnabled('google')) {
            throw new DomainException('Google sign-in is switched off. Use another way to sign in.');
        }
        return Response::redirect(GoogleClient::authUrl());
    }

    public function googleSignUp(Request $request): Response
    {
        if (!GoogleClient::enabled() || !$this->methodEnabled('google')) {
            throw new DomainException('Google sign-up is not available. Create an account with a code instead.');
        }
        return Response::redirect(GoogleClient::signUpUrl());
    }

    public function googleCallback(Request $request): Response
    {
        if (!GoogleClient::enabled() || !$this->methodEnabled('google')) {
            throw new DomainException('Google sign-in is not available.');
        }
        $profile = GoogleClient::profileFromCallback(
            (string) $request->input('state', ''),
            (string) $request->input('code', '')
        );
        $purpose = (string) ($profile['purpose'] ?? 'sign_in');
        $linkUserId = (int) Session::get('google_link_user_id', 0);
        Session::forget('google_link_user_id');
        if ($linkUserId > 0 && Auth::id() === $linkUserId) {
            GoogleClient::link($linkUserId, $profile['sub'], $profile['email']);
            return $this->redirect('/profile', 'Your Google account is now linked.');
        }
        $user = GoogleClient::userByGoogleSub($profile['sub']);
        if ($purpose === 'reset') {
            if ($user === null || !(int) $user['is_active']) {
                Session::flash('toast', ['type' => 'info', 'message' => 'No account is linked to that Google account. Use a code instead.']);
                return $this->redirect('/forgot-password');
            }
            $token = PasswordResetService::createVerifiedToken((int) $user['id']);
            return $this->view('auth/reset-password', ['resetId' => 0, 'token' => $token]);
        }
        if ($purpose === 'sign_up' && $user === null) {
            // Google verified the person; account details still come from sign-up,
            // with the Google profile held to link on completion.
            Session::put('google_signup_profile', $profile);
            Session::flash('toast', ['type' => 'info', 'message' => 'Google verified. Finish creating your account and it will be linked.']);
            return $this->redirect('/sign-up');
        }
        if ($user !== null) {
            if (!(int) $user['is_active'] || (int) ($user['is_blocked'] ?? 0)) {
                throw new DomainException('That account is not active.');
            }
            $this->assertMethodAllowed($user, 'google');
            AuditLog::record('sign_in', 'user', (int) $user['id'], null, ['method' => 'google']);
            if ((int) $user['must_change_password'] === 1) {
                Session::put('pending_user_id', (int) $user['id']);
                return $this->redirect('/change-password');
            }
            UserService::completeLogin($user);
            $this->handOverGuestCart((int) $user['id']);
            return $this->redirect($this->afterSignIn($user));
        }
        // No link: send the visitor to sign in by another way, or to sign up (a Google account
        // never creates an account by itself, LOG-04).
        Session::flash('toast', ['type' => 'info', 'message' => 'No account is linked to that Google account yet. Sign in first, then link it from your profile, or create an account.']);
        return $this->redirect('/sign-in');
    }

    // ---------- First password change (P1-AUTH-05) ----------

    public function changePasswordForm(Request $request): Response
    {
        $pendingId = (int) Session::get('pending_user_id', 0);
        $user = Auth::user();
        if ($pendingId === 0 && $user === null) {
            return $this->redirect('/sign-in');
        }
        return $this->view('auth/change-password', ['firstTime' => $user === null]);
    }

    public function changePassword(Request $request): Response
    {
        $input = $request->only(['password', 'password_confirmation']);
        Validator::validate($input, [
            'password' => 'required|string|max:100',
            'password_confirmation' => 'required|string|max:100',
        ], ['password' => 'New password', 'password_confirmation' => 'Repeat the new password']);
        if ($input['password'] !== $input['password_confirmation']) {
            throw new \App\Core\ValidationException(['password_confirmation' => 'The two passwords do not match.'], $input);
        }

        $userId = (int) Session::get('pending_user_id', 0);
        $user = $userId > 0
            ? Database::fetch('SELECT * FROM users WHERE id = ?', [$userId])
            : Auth::user();
        if ($user === null) {
            return $this->redirect('/sign-in');
        }
        $identifier = $user['student_id'] ?? $user['username'] ?? $user['mobile_number'];
        if ($error = UserService::checkPasswordPolicy((string) $input['password'], (string) $identifier)) {
            throw new \App\Core\ValidationException(['password' => $error], $input);
        }
        Database::update('users', ['password_hash' => password_hash((string) $input['password'], PASSWORD_DEFAULT), 'must_change_password' => false], ['id' => (int) $user['id']]);
        Session::forget('pending_user_id');
        AuditLog::record('password_changed', 'user', (int) $user['id'], null, ['context' => 'first sign-in']);
        if ((string) $user['approval_status'] === 'pending') {
            return $this->redirect('/waiting-for-approval');
        }
        UserService::completeLogin($user);
        return $this->redirect(Auth::home((string) $user['role']));
    }

    // ---------- Sign out ----------

    public function signOut(Request $request): Response
    {
        UserService::signOut();
        return $this->redirect('/sign-in', 'You are signed out.');
    }

    // ---------- Helpers ----------

    /** ?lang=ur|en on auth screens (guests cannot POST /language yet). */
    private function applyLanguageParam(Request $request): void
    {
        $language = (string) $request->query('lang', '');
        if (in_array($language, ['en', 'ur'], true)) {
            Session::put('language', $language);
            \App\Core\I18n::setLocale($language);
        }
    }


    private function otpEnabled(): bool
    {
        return \App\Services\SmsProvider::otpAvailable() && $this->methodEnabled('mobile_otp');
    }

    private function methodEnabled(string $code): bool
    {
        return (bool) Database::value('SELECT is_enabled FROM login_methods WHERE code = ?', [$code]);
    }

    private function userAllows(array $user, string $code): bool
    {
        $row = Database::fetch('SELECT is_enabled FROM user_login_methods WHERE user_id = ? AND method_code = ?', [(int) $user['id'], $code]);
        return $row === null ? true : (bool) $row['is_enabled'];
    }

    private function assertMethodAllowed(array $user, string $code): void
    {
        if (!$this->methodEnabled($code) || !$this->userAllows($user, $code)) {
            throw new DomainException('That way of signing in is switched off. Use another one.');
        }
    }

    /** A cart built before signing in belongs to the account once it exists. */
    private function handOverGuestCart(int $userId): void
    {
        $guestCart = Session::get('guest_cart');
        if (!is_array($guestCart) || $guestCart === []) {
            return;
        }
        try {
            \App\Services\CartService::adopt($userId, $guestCart);
        } catch (\Throwable $e) {
            Logger::error('Guest cart hand-over failed: ' . $e->getMessage());
        } finally {
            Session::forget('guest_cart');
        }
    }
}
