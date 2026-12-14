<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Phone;
use App\Core\Session;

/**
 * Customer sign-up (P1-AUTH-09). The account is created only after verification (AUTH-10 or
 * Google). Duplicates of student ID or mobile number are refused with a clear message (BR-16).
 */
final class SignUpService
{
    /**
     * Starts a sign-up: validates the form, refuses duplicates, stores a pending request
     * and issues the code. Returns ['request' => row, 'otp' => issue result].
     */
    public static function start(array $input): array
    {
        $rules = [
            'full_name' => 'required|string|max:100',
            'class_name' => 'nullable|string|max:50',
            'email' => 'nullable|string|max:190',
            'password' => 'required|string|max:100',
        ];
        $errors = \App\Core\Validator::check($input, $rules);
        $mobileInput = trim((string) ($input['mobile_number'] ?? ''));
        $mobile = $mobileInput === '' ? null : Phone::normalize($mobileInput);
        $email = mb_strtolower(trim((string) ($input['email'] ?? '')));
        $studentId = trim((string) ($input['student_id'] ?? ''));
        $identifier = $studentId !== '' ? $studentId : $email;
        if ($email === '' && $mobile === null) {
            $errors['email'] = 'Enter an email address or a valid mobile number.';
        } elseif ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if ($studentId !== '' && !preg_match('/^[A-Za-z0-9-]{3,30}$/', $studentId)) {
            $errors['student_id'] = 'Student IDs use letters, digits and dashes.';
        }
        if ($policyError = UserService::checkPasswordPolicy((string) ($input['password'] ?? ''), $identifier)) {
            $errors['password'] = $policyError;
        }
        if ($studentId !== '' && Database::exists('SELECT 1 FROM users WHERE student_id = ?', [$studentId])) {
            $errors['student_id'] = 'That student ID already has an account. Sign in instead, or contact the cafe.';
        }
        if ($email !== '' && Database::exists('SELECT 1 FROM users WHERE email = ?', [$email])) {
            $errors['email'] = 'That email already has an account. Sign in instead.';
        }
        if ($mobile !== null && Database::exists('SELECT 1 FROM users WHERE mobile_number = ?', [$mobile])) {
            $errors['mobile_number'] = 'That mobile number already has an account.';
        }
        if ($mobile === null && $mobileInput !== '') {
            $errors['mobile_number'] = 'Enter a valid mobile number, for example 0300 1234567.';
        }
        if ($errors !== []) {
            throw new \App\Core\ValidationException($errors, $input);
        }

        // A pending request expires with its code; new ones replace nothing until verified.
        $expires = \App\Core\Clock::addMinutes((int) Config::get('otp.minutes'));
        $requestId = Database::insert('signup_requests', [
            'full_name' => trim((string) $input['full_name']),
            'class_name' => !empty($input['class_name']) ? trim((string) $input['class_name']) : null,
            'student_id' => $studentId !== '' ? $studentId : null,
            'mobile_number' => $mobile,
            'email' => $email,
            'password_hash' => password_hash((string) $input['password'], PASSWORD_DEFAULT),
            'via' => 'otp',
            'channel' => 'web',
            'status' => 'pending',
            'created_at' => now_utc(),
            'expires_at' => $expires,
        ]);
        $otp = $email !== ''
            ? OtpService::issueEmail(OtpService::PURPOSE_SIGNUP, $email, null, $requestId)
            : OtpService::issue(OtpService::PURPOSE_SIGNUP, (string) $mobile, null, $requestId);
        return ['request_id' => $requestId, 'otp' => $otp];
    }

    /**
     * Verifies the code and creates the account. Signup approval is off by default (open item O3):
     * when the Admin turns it on, the account starts as pending.
     */
    public static function complete(int $requestId, string $code): int
    {
        return Database::transaction(function () use ($requestId, $code): int {
            $request = Database::fetch('SELECT * FROM signup_requests WHERE id = ? AND status = ?', [$requestId, 'pending']);
            if ($request === null) {
                throw new \App\Core\DomainException('This sign-up request has expired or was already used. Please start again.');
            }
            if (strtotime((string) $request['expires_at'] . ' UTC') < time()) {
                throw new \App\Core\DomainException('The sign-up request has expired. Please start again.');
            }
            if (!empty($request['email'])) {
                OtpService::verifyEmail(OtpService::PURPOSE_SIGNUP, (string) $request['email'], $code);
            } else {
                OtpService::verify(OtpService::PURPOSE_SIGNUP, (string) $request['mobile_number'], $code);
            }

            // Duplicates are refused a second time: someone may have signed up in between (BR-16).
            if ($request['student_id'] !== null && Database::exists('SELECT 1 FROM users WHERE student_id = ?', [$request['student_id']])) {
                throw new \App\Core\DomainException('That student ID already has an account.');
            }
            if (!empty($request['email']) && Database::exists('SELECT 1 FROM users WHERE email = ?', [$request['email']])) {
                throw new \App\Core\DomainException('That email already has an account.');
            }
            if (!empty($request['mobile_number']) && Database::exists('SELECT 1 FROM users WHERE mobile_number = ?', [$request['mobile_number']])) {
                throw new \App\Core\DomainException('That mobile number already has an account.');
            }
            $approval = \App\Core\Settings::bool('signup_approval') ? 'pending' : 'approved';
            $userId = Database::insert('users', [
                'role' => 'customer',
                'full_name' => $request['full_name'],
                'class_name' => $request['class_name'],
                'student_id' => $request['student_id'],
                'mobile_number' => $request['mobile_number'],
                'mobile_verified_at' => !empty($request['mobile_number']) ? now_utc() : null,
                'email' => $request['email'],
                'password_hash' => $request['password_hash'],
                'approval_status' => $approval,
                'created_at' => now_utc(),
                'updated_at' => now_utc(),
            ]);
            Database::update('signup_requests', ['status' => 'completed'], ['id' => $requestId]);
            AuditLog::record('sign_up_completed', 'user', $userId, null, ['via' => 'otp', 'approval' => $approval]);
            if ($approval === 'pending') {
                NotificationService::notifyAdmin('signup_pending', 'New sign-up waiting for approval',
                    $request['full_name'] . ' signed up and is waiting for Admin approval.',
                    '/admin/users', 'signup-pending-' . $userId);
            }
            return $userId;
        });
    }
}
