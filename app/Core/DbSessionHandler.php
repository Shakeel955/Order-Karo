<?php
declare(strict_types=1);

namespace App\Core;

use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;

/**
 * Keeps PHP sessions in the sessions table. The row id is the SHA-256 hash of the session id,
 * so the table never holds a value that could be used to take over a session.
 */
final class DbSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $payload = Database::value('SELECT payload FROM sessions WHERE id = ? AND revoked_at IS NULL', [Session::keyFor($id)]);
        return $payload === null ? '' : (string) $payload;
    }

    public function write(string $id, string $data): bool
    {
        $meta = Session::description();
        $now = now_utc();
        Database::run(
            'INSERT INTO sessions (id, user_id, screen, ip_address, user_agent, payload, last_activity_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), user_id = VALUES(user_id), screen = VALUES(screen),
                 last_activity_at = VALUES(last_activity_at)',
            [Session::keyFor($id), $meta['user_id'], $meta['screen'], $meta['ip'], $meta['user_agent'], $data, $now, $now]
        );
        return true;
    }

    public function destroy(string $id): bool
    {
        Database::delete('sessions', ['id' => Session::keyFor($id)]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        $stmt = Database::run('DELETE FROM sessions WHERE last_activity_at < ?', [gmdate('Y-m-d H:i:s', time() - $max_lifetime)]);
        return $stmt->rowCount();
    }

    /** With strict sessions on, PHP asks whether an id it was given is one we issued and still accept. */
    public function validateId(string $id): bool
    {
        return Database::exists('SELECT 1 FROM sessions WHERE id = ? AND revoked_at IS NULL', [Session::keyFor($id)]);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $meta = Session::description();
        Database::update('sessions', [
            'last_activity_at' => now_utc(),
            'user_id' => $meta['user_id'],
            'screen' => $meta['screen'],
        ], ['id' => Session::keyFor($id)]);
        return true;
    }
}
