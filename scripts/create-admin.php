<?php
declare(strict_types=1);

/**
 * Creates the first production Admin without demo credentials.
 * Required environment variables: ADMIN_USERNAME, ADMIN_FULL_NAME, ADMIN_PASSWORD.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Env;

$username = trim((string) Env::get('ADMIN_USERNAME', ''));
$fullName = trim((string) Env::get('ADMIN_FULL_NAME', ''));
$password = (string) Env::get('ADMIN_PASSWORD', '');

if ($username === '' || $fullName === '' || $password === '') {
    fwrite(STDERR, "Set ADMIN_USERNAME, ADMIN_FULL_NAME and ADMIN_PASSWORD before running this script.\n");
    exit(1);
}
if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $username)) {
    fwrite(STDERR, "ADMIN_USERNAME must be 3-30 characters: letters, digits, dots, underscores or hyphens.\n");
    exit(1);
}
if (strlen($password) < 12 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
    fwrite(STDERR, "ADMIN_PASSWORD must be at least 12 characters and contain letters and digits.\n");
    exit(1);
}
try {
    if (Database::exists('SELECT 1 FROM users WHERE username = ?', [$username])) {
        fwrite(STDERR, "That Admin username already exists.\n");
        exit(1);
    }
    $now = now_utc();
    $id = Database::insert('users', [
        'role' => 'admin',
        'full_name' => $fullName,
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'must_change_password' => 0,
        'approval_status' => 'approved',
        'is_active' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ]);
    echo "Created production Admin ID $id. The password is not printed or stored in plaintext.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Admin creation failed: ' . $e->getMessage() . "\n");
    exit(1);
}
