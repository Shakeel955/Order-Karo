<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Services\UserService;

/**
 * Users and access (P1-AUTH-03, 14; LOG-05): list with search and filters, create, edit,
 * deactivate, reactivate, reset password, approve sign-ups, unlink Google, CSV import.
 */
final class UsersController extends Controller
{
    private const IMPORTABLE_ROLES = ['customer'];

    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        [$rows, $total] = self::search(
            (string) $request->query('q', ''),
            (string) $request->query('role', ''),
            (string) $request->query('status', ''),
            max(1, (int) $request->query('page', 1))
        );
        return $this->view('admin/users/index', [
            'activeNav' => 'users',
            'title' => 'Users and access',
            'users' => $rows,
            'total' => $total,
            'page' => (int) $request->query('page', 1),
            'pages' => (int) ceil($total / 20),
            'q' => (string) $request->query('q', ''),
            'role' => (string) $request->query('role', ''),
            'status' => (string) $request->query('status', ''),
        ]);
    }

    /** Shared list query with search and filters (ADM-07). */
    public static function search(string $q, string $role, string $status, int $page = 1, int $perPage = 20): array
    {
        $where = ['NOT ' . \App\Services\UserService::GUEST_SQL];
        $params = [];
        if ($q !== '') {
            $where[] = '(full_name LIKE ? OR student_id LIKE ? OR username LIKE ? OR mobile_number LIKE ?)';
            $like = "%$q%";
            array_push($params, $like, $like, $like, $like);
        }
        if ($role !== '') {
            $where[] = 'role = ?';
            $params[] = $role;
        }
        if ($status === 'active') {
            $where[] = 'is_active = TRUE';
        } elseif ($status === 'inactive') {
            $where[] = 'is_active = FALSE';
        } elseif ($status === 'pending') {
            $where[] = 'approval_status = ?';
            $params[] = 'pending';
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM users WHERE $whereSql", $params);
        $offset = max(0, ($page - 1) * $perPage);
        $rows = Database::fetchAll(
            "SELECT * FROM users WHERE $whereSql ORDER BY created_at DESC, id DESC LIMIT $perPage OFFSET $offset",
            $params
        );
        return [$rows, $total];
    }

    public function create(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/users/form', ['activeNav' => 'users', 'title' => 'New user', 'user' => null]);
    }

    public function store(Request $request): Response
    {
        Auth::require(['admin']);
        $input = $request->only(['full_name', 'role', 'username', 'student_id', 'class_name', 'mobile_number', 'password']);
        Validator::validate($input, [
            'full_name' => 'required|string|max:100',
            'role' => 'required|in:customer,order_taker,kitchen_staff,admin',
            'username' => 'nullable|string|max:30',
            'student_id' => 'nullable|string|max:30',
            'class_name' => 'nullable|string|max:50',
            'mobile_number' => 'nullable|string|max:20',
            'password' => 'required|string|max:100',
        ], ['full_name' => 'Full name']);
        $mobile = \App\Core\Phone::normalize((string) ($input['mobile_number'] ?? ''));
        if (trim((string) ($input['mobile_number'] ?? '')) !== '' && $mobile === null) {
            throw new \App\Core\ValidationException(['mobile_number' => 'Enter a valid mobile number, for example 0300 1234567.'], $input);
        }
        foreach (['username' => $input['username'], 'student_id' => $input['student_id']] as $column => $value) {
            $value = trim((string) $value);
            if ($value !== '' && Database::exists("SELECT 1 FROM users WHERE $column = ?", [$value])) {
                throw new \App\Core\ValidationException([$column => 'That value is already used by another account.'], $input);
            }
        }
        if ($mobile !== null && Database::exists('SELECT 1 FROM users WHERE mobile_number = ?', [$mobile])) {
            throw new \App\Core\ValidationException(['mobile_number' => 'That mobile number is already used by another account.'], $input);
        }
        if (trim((string) ($input['username'] ?? '')) === '' && trim((string) ($input['student_id'] ?? '')) === '' && $mobile === null) {
            throw new \App\Core\ValidationException(['username' => 'Give the account a username, a student ID or a mobile number, or it can never sign in.'], $input);
        }
        $identifier = trim((string) ($input['student_id'] ?? '')) ?: trim((string) ($input['username'] ?? ''));
        if ($policyError = UserService::checkPasswordPolicy((string) $input['password'], $identifier)) {
            throw new \App\Core\ValidationException(['password' => $policyError], $input);
        }
        $userId = Database::insert('users', [
            'custom_role_id' => \App\Services\PermissionService::assign(0, (string) $input['role'], (int) $request->input('custom_role_id', 0)),
            'role' => (string) $input['role'],
            'full_name' => trim((string) $input['full_name']),
            'username' => trim((string) ($input['username'] ?? '')) ?: null,
            'student_id' => trim((string) ($input['student_id'] ?? '')) ?: null,
            'class_name' => !empty($input['class_name']) ? trim((string) $input['class_name']) : null,
            'mobile_number' => $mobile,
            // Not verified until the user proves it with a code.
            'mobile_verified_at' => null,
            'password_hash' => password_hash((string) $input['password'], PASSWORD_DEFAULT),
            // Accounts the Admin creates start with a temporary password (P1-AUTH-05).
            'must_change_password' => true,
            'approval_status' => 'approved',
            'created_by' => Auth::id(),
            'created_at' => now_utc(),
            'updated_at' => now_utc(),
        ]);
        AuditLog::record('user_created', 'user', $userId, null, ['full_name' => $input['full_name'], 'role' => $input['role']]);
        return $this->redirect('/admin/users', 'The account was created. It signs in with the password you set, and must change it at first sign-in.');
    }

    public function edit(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if ($user === null) {
            $this->notFound('No such user.');
        }
        $methods = Database::fetchAll(
            'SELECT lm.code, lm.name, COALESCE(ulm.is_enabled, TRUE) AS user_enabled
             FROM login_methods lm LEFT JOIN user_login_methods ulm
               ON ulm.method_code = lm.code AND ulm.user_id = ?
             ORDER BY lm.sort_order', [(int) $id]);
        return $this->view('admin/users/form', ['activeNav' => 'users', 'title' => 'Edit user', 'user' => $user, 'loginMethods' => $methods]);
    }

    public function update(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if ($user === null) {
            $this->notFound('No such user.');
        }
        $input = $request->only(['full_name', 'role', 'username', 'student_id', 'class_name', 'mobile_number']);
        Validator::validate($input, [
            'full_name' => 'required|string|max:100',
            'role' => 'required|in:customer,order_taker,kitchen_staff,admin',
            'username' => 'nullable|string|max:30',
            'student_id' => 'nullable|string|max:30',
            'class_name' => 'nullable|string|max:50',
            'mobile_number' => 'nullable|string|max:20',
        ], ['full_name' => 'Full name']);
        $mobile = \App\Core\Phone::normalize((string) ($input['mobile_number'] ?? ''));
        if (trim((string) ($input['mobile_number'] ?? '')) !== '' && $mobile === null) {
            throw new \App\Core\ValidationException(['mobile_number' => 'Enter a valid mobile number, for example 0300 1234567.'], $input);
        }
        if ((int) $id === Auth::id() && (string) $input['role'] !== 'admin') {
            throw new \App\Core\DomainException('You cannot change your own role away from Admin while signed in.');
        }
        foreach (['username' => $input['username'], 'student_id' => $input['student_id']] as $column => $value) {
            $value = trim((string) $value);
            if ($value !== '' && Database::exists("SELECT 1 FROM users WHERE $column = ? AND id <> ?", [$value, (int) $id])) {
                throw new \App\Core\ValidationException([$column => 'That value is already used by another account.'], $input);
            }
        }
        if ($mobile !== null && Database::exists('SELECT 1 FROM users WHERE mobile_number = ? AND id <> ?', [$mobile, (int) $id])) {
            throw new \App\Core\ValidationException(['mobile_number' => 'That mobile number is already used by another account.'], $input);
        }
        if ((int) $id === Auth::id() && (int) $request->input('custom_role_id', 0) !== (int) ($user['custom_role_id'] ?? 0)) {
            throw new \App\Core\DomainException('You cannot change your own custom role. Ask another Admin.');
        }
        $new = [
            'custom_role_id' => \App\Services\PermissionService::assign((int) $id, (string) $input['role'], (int) $request->input('custom_role_id', 0)),
            'role' => (string) $input['role'],
            'full_name' => trim((string) $input['full_name']),
            'username' => trim((string) ($input['username'] ?? '')) ?: null,
            'student_id' => trim((string) ($input['student_id'] ?? '')) ?: null,
            'class_name' => !empty($input['class_name']) ? trim((string) $input['class_name']) : null,
            'mobile_number' => $mobile,
            // A changed mobile must be verified again before OTP/mobile sign-in.
            'mobile_verified_at' => $mobile === $user['mobile_number'] ? $user['mobile_verified_at'] : null,
            'updated_at' => now_utc(),
        ];
        Database::transaction(function () use ($id, $user, $new, $request): void {
            Database::update('users', $new, ['id' => (int) $id]);
            AuditLog::record('user_updated', 'user', (int) $id, self::snapshot($user), $new);
            if ($request->input('login_methods_present') !== null) {
                $enabled = array_map('strval', (array) $request->input('login_method', []));
                foreach (Database::fetchAll('SELECT code FROM login_methods') as $method) {
                    $on = in_array($method['code'], $enabled, true);
                    Database::upsert(
                        'user_login_methods',
                        ['user_id' => (int) $id, 'method_code' => $method['code'], 'is_enabled' => $on],
                        ['user_id', 'method_code'],
                        ['is_enabled']
                    );
                }
                AuditLog::record('user_login_methods_changed', 'user', (int) $id, null, ['enabled' => $enabled]);
            }
        });
        return $this->redirect('/admin/users', 'The user was saved.');
    }

    public function deactivate(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if ($user === null || !(int) $user['is_active']) {
            return $this->redirect('/admin/users', 'That user is already deactivated.', 'info');
        }
        if ((int) $user['id'] === Auth::id()) {
            throw new \App\Core\DomainException('You cannot deactivate your own account while signed in.');
        }
        Database::update('users', ['is_active' => false, 'deactivated_at' => now_utc(), 'updated_at' => now_utc()], ['id' => (int) $id]);
        // Open sessions end within one minute: the next request sees the revoked account (P1-AUTH-03).
        Database::run('UPDATE sessions SET revoked_at = ?, revoked_by = ? WHERE user_id = ? AND revoked_at IS NULL', [now_utc(), Auth::id(), (int) $id]);
        AuditLog::record('user_deactivated', 'user', (int) $id, ['is_active' => true], ['is_active' => false]);
        return $this->redirect('/admin/users', 'The user was deactivated and their sessions ended.');
    }

    public function reactivate(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        if (!Database::exists('SELECT 1 FROM users WHERE id = ?', [(int) $id])) {
            $this->notFound('No such user.');
        }
        Database::update('users', ['is_active' => true, 'deactivated_at' => null, 'updated_at' => now_utc()], ['id' => (int) $id]);
        AuditLog::record('user_reactivated', 'user', (int) $id, ['is_active' => false], ['is_active' => true]);
        return $this->redirect('/admin/users', 'The user was reactivated.');
    }

    /** Reset to a fresh temporary password; a reset forces a change at next sign-in (P1-AUTH-05). */
    public function resetPassword(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if ($user === null) {
            $this->notFound('No such user.');
        }
        $temporary = 'Temp' . random_int(100000, 999999) . '!';
        Database::update('users', ['password_hash' => password_hash($temporary, PASSWORD_DEFAULT), 'must_change_password' => true, 'failed_sign_ins' => 0, 'locked_until' => null], ['id' => (int) $id]);
        Database::run('UPDATE sessions SET revoked_at = ?, revoked_by = ? WHERE user_id = ? AND revoked_at IS NULL', [now_utc(), Auth::id(), (int) $id]);
        AuditLog::record('password_reset_by_admin', 'user', (int) $id);
        Session::flash('toast', ['type' => 'success', 'message' => "Password reset. Temporary password: $temporary — give it to the user; a new one must be set at first sign-in."]);
        return $this->redirect('/admin/users');
    }

    public function approve(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $user = Database::fetch('SELECT approval_status, full_name FROM users WHERE id = ?', [(int) $id]);
        if ($user === null) {
            $this->notFound('No such user.');
        }
        Database::update('users', ['approval_status' => 'approved', 'updated_at' => now_utc()], ['id' => (int) $id]);
        AuditLog::record('user_approved', 'user', (int) $id, ['approval_status' => $user['approval_status']], ['approval_status' => 'approved']);
        return $this->redirect('/admin/users?status=pending', 'The account was approved and can order now.');
    }

    public function unlinkGoogle(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        \App\Services\GoogleClient::unlink((int) $id);
        return $this->redirect('/admin/users', 'The Google account was unlinked.');
    }

    /**
     * Deletes a record only if it was never used (ADM-08). A user with orders, payments or
     * sessions is refused: the Admin is offered Deactivate instead.
     */
    public function delete(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if ($user === null) {
            $this->notFound('No such user.');
        }
        $used = (int) Database::value('SELECT COUNT(*) FROM orders WHERE customer_user_id = ?', [(int) $id])
            + (int) Database::value('SELECT COUNT(*) FROM orders WHERE created_by_user_id = ?', [(int) $id])
            + (int) Database::value('SELECT COUNT(*) FROM payments WHERE confirmed_by_user_id = ?', [(int) $id])
            + (int) Database::value('SELECT COUNT(*) FROM audit_log WHERE actor_user_id = ?', [(int) $id]);
        if ($used > 0) {
            throw new \App\Core\DomainException('This user has history (' . $used . ' records), so it cannot be deleted. Use Deactivate instead.');
        }
        Database::transaction(function () use ($user, $id): void {
            AuditLog::record('user_deleted', 'user', (int) $id, self::snapshot($user));
            Database::delete('users', ['id' => (int) $id]);
        });
        return $this->redirect('/admin/users', 'The user was deleted.');
    }

    /** Block or unblock ordering for a customer, with a reason shown to them (P2-SYS-01). */
    public function orderBlock(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if ($user === null) {
            $this->notFound('No such user.');
        }
        $raw = $request->input('order_blocked', $request->input('blocked', $request->input('is_blocked')));
        $blocked = $raw === null
            ? !(int) ($user['order_blocked'] ?? 0)
            : filter_var($raw, FILTER_VALIDATE_BOOLEAN);
        $reason = trim((string) $request->input('reason', ''));
        if ($blocked && $reason === '') {
            throw new \App\Core\DomainException('Give a reason for blocking ordering. The customer sees it when they try to order.');
        }
        Database::update('users', [
            'order_blocked' => $blocked,
            'order_block_reason' => $blocked ? mb_substr($reason, 0, 200) : null,
            'updated_at' => now_utc(),
        ], ['id' => (int) $id]);
        AuditLog::record($blocked ? 'user_order_blocked' : 'user_order_unblocked', 'user', (int) $id,
            ['order_blocked' => (int) ($user['order_blocked'] ?? 0), 'reason' => $user['order_block_reason'] ?? null],
            ['order_blocked' => $blocked, 'reason' => $blocked ? $reason : null]);
        return $this->back($request, '/admin/users',
            $blocked
                ? 'Ordering is blocked for ' . $user['full_name'] . '. They can still sign in and see past orders.'
                : 'Ordering is unblocked for ' . $user['full_name'] . '.');
    }

    /** Admin resets a staff PIN; a new one is set at next use (P3-PIN-04). */
    public function resetPin(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $user = Database::fetch('SELECT id, full_name FROM users WHERE id = ?', [(int) $id]);
        if ($user === null) {
            $this->notFound('No such user.');
        }
        \App\Services\PinService::resetPin((int) $id, $admin);
        return $this->back($request, '/admin/users',
            'PIN reset for ' . $user['full_name'] . '. They set a new PIN at next use.');
    }

    // ---------- CSV import (P1-AUTH-04, ADM-04) ----------

    public function importForm(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/users/import', ['activeNav' => 'users', 'title' => 'Import students']);
    }

    public function importPreview(Request $request): Response
    {
        Auth::require(['admin']);
        $rows = self::parseCsv($request);
        Session::put('users_import_preview', $rows);
        return $this->view('admin/users/import', [
            'activeNav' => 'users',
            'title' => 'Import students',
            'preview' => $rows,
            'validCount' => count(array_filter($rows, fn (array $r) => $r['valid'])),
        ]);
    }

    public function import(Request $request): Response
    {
        Auth::require(['admin']);
        $rows = Session::get('users_import_preview');
        Session::forget('users_import_preview');
        if (!is_array($rows)) {
            $rows = self::parseCsv($request);
        }
        $created = 0;
        $skipped = [];
        $credentials = [];
        foreach ($rows as $row) {
            if (!$row['valid']) {
                $skipped[] = $row;
                continue;
            }
            if (Database::exists('SELECT 1 FROM users WHERE student_id = ?', [$row['student_id']])) {
                $skipped[] = $row + ['reason' => 'Duplicate student ID — skipped'];
                continue;
            }
            $temporary = 'Welcome' . random_int(100000, 999999) . '!';
            Database::insert('users', [
                'role' => 'customer',
                'full_name' => $row['name'],
                'student_id' => $row['student_id'],
                'class_name' => $row['class'] !== '' ? $row['class'] : null,
                'password_hash' => password_hash($temporary, PASSWORD_DEFAULT),
                'must_change_password' => true,
                'approval_status' => 'approved',
                'created_by' => Auth::id(),
                'created_at' => now_utc(),
                'updated_at' => now_utc(),
            ]);
            $created++;
            $credentials[] = ['student_id' => $row['student_id'], 'name' => $row['name'], 'temporary_password' => $temporary];
        }
        AuditLog::record('users_imported', 'user', null, null, ['created' => $created, 'skipped' => count($skipped)]);
        return $this->view('admin/users/import', [
            'activeNav' => 'users',
            'title' => 'Import students',
            'result' => ['created' => $created, 'skipped' => $skipped, 'credentials' => $credentials],
        ]);
    }

    /** Export the current list as CSV (ADM-04). */
    public function export(Request $request): Response
    {
        Auth::require(['admin']);
        [$rows] = self::search(
            (string) $request->query('q', ''),
            (string) $request->query('role', ''),
            (string) $request->query('status', ''),
            1,
            100000
        );
        $lines = ['student_id,username,full_name,class,role,mobile,active,approval'];
        foreach ($rows as $user) {
            $lines[] = implode(',', [
                $user['student_id'] ?? '', $user['username'] ?? '', self::csvCell($user['full_name']),
                self::csvCell((string) ($user['class_name'] ?? '')), $user['role'],
                self::csvCell(\App\Core\Phone::local($user['mobile_number'])),
                (int) $user['is_active'] ? 'yes' : 'no', $user['approval_status'],
            ]);
        }
        return new \App\Core\Response(implode("\n", $lines) . "\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="users-' . gmdate('Ymd-His') . '.csv"',
        ]);
    }

    /** Reads and checks the uploaded CSV. Returns one row per line with validity and a reason. */
    private static function parseCsv(Request $request): array
    {
        $file = $request->file('csv');
        if ($file === null) {
            throw new \App\Core\ValidationException(['csv' => 'Choose a CSV file to upload.'], []);
        }
        if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'csv') {
            throw new \App\Core\ValidationException(['csv' => 'The file must be a .csv file.'], []);
        }
        $content = (string) file_get_contents((string) $file['tmp_name']);
        $content = str_replace("\xef\xbb\xbf", '', $content); // strip a UTF-8 BOM
        $lines = array_filter(array_map('trim', explode("\n", $content)), fn (string $l) => $l !== '');
        $rows = [];
        foreach ($lines as $index => $line) {
            if ($index === 0 && stripos($line, 'student') !== false) {
                continue; // header row
            }
            $parts = array_map('trim', str_getcsv($line));
            [$studentId, $name, $class] = array_pad($parts, 3, '');
            $reason = null;
            if (!preg_match('/^[A-Za-z0-9-]{3,30}$/', $studentId)) {
                $reason = 'Student ID must be 3 to 30 letters, digits or dashes.';
            } elseif ($name === '' || mb_strlen($name) > 100) {
                $reason = 'Name is required (up to 100 characters).';
            } elseif (mb_strlen($class) > 50) {
                $reason = 'Class is too long (up to 50 characters).';
            }
            $rows[] = ['student_id' => $studentId, 'name' => $name, 'class' => $class, 'valid' => $reason === null, 'reason' => $reason];
        }
        return $rows;
    }

    private static function csvCell(string $value): string
    {
        return str_contains($value, ',') || str_contains($value, '"') ? '"' . str_replace('"', '""', $value) . '"' : $value;
    }

    private static function snapshot(array $user): array
    {
        return [
            'role' => $user['role'], 'full_name' => $user['full_name'], 'username' => $user['username'],
            'student_id' => $user['student_id'], 'class_name' => $user['class_name'],
            'mobile' => \App\Core\Phone::mask($user['mobile_number']), 'is_active' => (int) $user['is_active'],
            'approval_status' => $user['approval_status'],
        ];
    }
}
