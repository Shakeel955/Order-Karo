<?php
declare(strict_types=1);

namespace App\Core;

/**
 * The audit log: one add-only entry for every sensitive action (P1-AUD-01).
 * Write it inside the same transaction as the change it describes.
 */
final class AuditLog
{
    /** Keys whose values are never written to the log. */
    private const SECRETS = [
        'password', 'password_hash', 'password_confirmation', 'current_password', 'new_password',
        'otp', 'code', 'code_hash', 'pin', 'pin_hash', 'token', 'token_hash', '_token', '_csrf', 'secret',
    ];

    public static function record(
        string $action,
        ?string $recordType = null,
        int|string|null $recordId = null,
        ?array $old = null,
        ?array $new = null,
        ?array $actor = null,
    ): void {
        $user = Auth::user();
        Database::insert('audit_log', [
            'actor_user_id' => $actor['id'] ?? ($user['id'] ?? null),
            'actor_name' => $actor['name'] ?? ($user['full_name'] ?? null),
            'actor_role' => $actor['role'] ?? ($user['role'] ?? null),
            'action' => $action,
            'record_type' => $recordType,
            'record_id' => $recordId === null ? null : (string) $recordId,
            'old_value' => $old === null ? null : self::encode($old),
            'new_value' => $new === null ? null : self::encode($new),
            'ip_address' => App::request()?->ip(),
            'created_at' => now_utc(),
        ]);
    }

    private static function encode(array $values): string
    {
        return (string) json_encode(self::withoutSecrets($values), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private static function withoutSecrets(array $values): array
    {
        $clean = [];
        foreach ($values as $key => $value) {
            if (in_array(strtolower((string) $key), self::SECRETS, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? self::withoutSecrets($value) : $value;
        }
        return $clean;
    }
}
