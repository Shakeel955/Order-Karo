<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;

/**
 * Staff communication (COM-01 to 07): short messages between counter and kitchen,
 * item reports, handover notes and presence. Nothing here is editable or deletable;
 * the Admin can search it all (COM-06).
 */
final class CommunicationService
{
    /** Which screen a role sends to / receives on. */
    public const SCREENS = ['counter', 'kitchen'];

    public static function screenForRole(string $role): ?string
    {
        return match ($role) {
            'order_taker' => 'counter',
            'kitchen_staff' => 'kitchen',
            default => null,
        };
    }

    /** A message of up to 200 characters to the other screen (COM-02). */
    public static function sendMessage(array $sender, string $toScreen, string $body): array
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 200) {
            throw new DomainException('Write a message of up to 200 characters.');
        }
        if (!in_array($toScreen, self::SCREENS, true)) {
            throw new DomainException('Choose who the message is for: Counter or Kitchen.');
        }
        $id = Database::insert('staff_messages', [
            'sender_user_id' => (int) $sender['id'],
            'sender_name' => $sender['full_name'],
            'sender_role' => $sender['role'],
            'to_screen' => $toScreen,
            'body' => $body,
            'created_at' => now_utc(),
        ]);
        AuditLog::record('staff_message_sent', 'staff_message', $id, null, ['to_screen' => $toScreen, 'body' => $body]);
        Events::push('staff.message', ['id' => $id, 'to_screen' => $toScreen], $toScreen === 'kitchen' ? 'kitchen_staff' : 'order_taker');
        Events::push('staff.message', ['id' => $id, 'to_screen' => $toScreen], 'admin');
        return Database::fetch('SELECT * FROM staff_messages WHERE id = ?', [$id]);
    }

    /** Unread messages for a screen, shown as a banner until read (COM-02). */
    public static function unreadFor(string $screen): array
    {
        return Database::fetchAll(
            'SELECT * FROM staff_messages WHERE to_screen = ? AND read_at IS NULL ORDER BY created_at, id',
            [$screen]
        );
    }

    /** Marks every unread message for the screen read by this person, with the time. */
    public static function acknowledgeMessages(string $screen, array $reader): int
    {
        $count = Database::run(
            'UPDATE staff_messages SET read_at = ?, read_by_user_id = ?, read_by_name = ?
             WHERE to_screen = ? AND read_at IS NULL',
            [now_utc(), (int) $reader['id'], $reader['full_name'], $screen]
        )->rowCount();
        if ($count > 0) {
            AuditLog::record('staff_messages_read', 'staff_message', null, null, ['screen' => $screen, 'count' => $count]);
            Events::push('staff.message.read', ['screen' => $screen], 'staff');
        }
        return $count;
    }

    /** Kitchen reports an item cannot be made; counter and Admin are notified (COM-04). */
    public static function reportItem(array $reporter, ?int $menuItemId, string $itemName, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 100) {
            throw new DomainException('Give a short reason, up to 100 characters.');
        }
        if ($menuItemId !== null && $menuItemId > 0) {
            $item = Database::fetch('SELECT id, name FROM menu_items WHERE id = ?', [$menuItemId]);
            if ($item === null) {
                throw new DomainException('That menu item does not exist.');
            }
            $itemName = (string) $item['name'];
        } elseif (trim($itemName) === '') {
            throw new DomainException('Choose the item that cannot be made.');
        }
        $id = Database::insert('item_reports', [
            'menu_item_id' => $menuItemId !== null && $menuItemId > 0 ? $menuItemId : null,
            'item_name' => mb_substr(trim($itemName), 0, 100),
            'reason' => $reason,
            'reported_by_user_id' => (int) $reporter['id'],
            'reported_by_name' => $reporter['full_name'],
            'created_at' => now_utc(),
        ]);
        AuditLog::record('item_reported_unavailable', 'menu_item', $menuItemId, null, [
            'item' => $itemName, 'reason' => $reason,
        ]);
        NotificationService::notifyAdmin(
            'item_report',
            'Kitchen cannot make ' . $itemName,
            $reporter['full_name'] . ' reported: ' . $reason,
            '/admin/menu',
            'item-report-' . $id
        );
        Events::push('item.reported', ['id' => $id, 'item' => $itemName], 'order_taker');
        Events::push('item.reported', ['id' => $id, 'item' => $itemName], 'admin');
        return Database::fetch('SELECT * FROM item_reports WHERE id = ?', [$id]);
    }

    public static function recentReports(int $limit = 10): array
    {
        return Database::fetchAll('SELECT * FROM item_reports ORDER BY created_at DESC, id DESC LIMIT ' . (int) $limit);
    }

    /** A handover note for the next shift (COM-05). Audience is a screen or 'all_staff'. */
    public static function addHandover(array $author, string $audience, string $body): array
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 500) {
            throw new DomainException('Write a handover note of up to 500 characters.');
        }
        if (!in_array($audience, ['counter', 'kitchen', 'all_staff'], true)) {
            throw new DomainException('Choose who the handover note is for.');
        }
        $id = Database::insert('handover_notes', [
            'author_user_id' => (int) $author['id'],
            'author_name' => $author['full_name'],
            'author_role' => $author['role'],
            'audience' => $audience,
            'body' => $body,
            'created_at' => now_utc(),
        ]);
        // The author has obviously read their own note.
        Database::insert('handover_note_reads', ['note_id' => $id, 'user_id' => (int) $author['id'], 'read_at' => now_utc()]);
        AuditLog::record('handover_note_added', 'handover_note', $id, null, ['audience' => $audience, 'body' => $body]);
        Events::push('handover.added', ['id' => $id, 'audience' => $audience], 'staff');
        return Database::fetch('SELECT * FROM handover_notes WHERE id = ?', [$id]);
    }

    /** Handover notes this person still has to acknowledge (COM-05). */
    public static function pendingHandover(array $user): array
    {
        $screen = self::screenForRole((string) $user['role']);
        $audiences = $user['role'] === 'admin' ? ['counter', 'kitchen', 'all_staff'] : array_filter([$screen, 'all_staff']);
        if ($audiences === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($audiences), '?'));
        return Database::fetchAll(
            "SELECT hn.* FROM handover_notes hn
             WHERE hn.audience IN ($marks)
               AND NOT EXISTS (SELECT 1 FROM handover_note_reads r WHERE r.note_id = hn.id AND r.user_id = ?)
             ORDER BY hn.created_at, hn.id",
            [...array_values($audiences), (int) $user['id']]
        );
    }

    public static function acknowledgeHandover(array $user): int
    {
        $pending = self::pendingHandover($user);
        foreach ($pending as $note) {
            Database::run(
                'INSERT IGNORE INTO handover_note_reads (note_id, user_id, read_at) VALUES (?, ?, ?)',
                [(int) $note['id'], (int) $user['id'], now_utc()]
            );
        }
        if ($pending !== []) {
            AuditLog::record('handover_acknowledged', 'handover_note', null, null, ['count' => count($pending)]);
        }
        return count($pending);
    }

    /**
     * Admin search over messages, notes, reports and handovers (COM-06):
     * by author, date and order number. Read-only; the search itself is audited.
     */
    public static function adminSearch(array $filters = []): array
    {
        $author = trim((string) ($filters['author'] ?? ''));
        $date = trim((string) ($filters['date'] ?? ''));
        $orderNumber = trim((string) ($filters['order'] ?? ''));
        [$start, $end] = $date !== '' ? \App\Core\Clock::dayRange($date) : [null, null];

        $filter = static function (string $authorColumn, string $dateColumn) use ($author, $start, $end): array {
            $where = ['1 = 1'];
            $params = [];
            if ($author !== '') {
                $where[] = "$authorColumn LIKE ?";
                $params[] = "%$author%";
            }
            if ($start !== null) {
                $where[] = "$dateColumn >= ? AND $dateColumn < ?";
                array_push($params, $start, $end);
            }
            return [implode(' AND ', $where), $params];
        };

        [$w, $p] = $filter('sender_name', 'created_at');
        $messages = Database::fetchAll("SELECT * FROM staff_messages WHERE $w ORDER BY created_at DESC LIMIT 100", $p);

        [$w, $p] = $filter('author_name', 'created_at');
        $handovers = Database::fetchAll("SELECT * FROM handover_notes WHERE $w ORDER BY created_at DESC LIMIT 100", $p);

        [$w, $p] = $filter('reported_by_name', 'created_at');
        $reports = Database::fetchAll("SELECT * FROM item_reports WHERE $w ORDER BY created_at DESC LIMIT 100", $p);

        $notesWhere = ['1 = 1'];
        $notesParams = [];
        if ($author !== '') {
            $notesWhere[] = 'n.author_name LIKE ?';
            $notesParams[] = "%$author%";
        }
        if ($start !== null) {
            $notesWhere[] = 'n.created_at >= ? AND n.created_at < ?';
            array_push($notesParams, $start, $end);
        }
        if ($orderNumber !== '') {
            $notesWhere[] = 'o.number LIKE ?';
            $notesParams[] = "%$orderNumber%";
        }
        $notes = Database::fetchAll(
            'SELECT n.*, o.number, o.public_id AS order_public_id FROM order_notes n
             JOIN orders o ON o.id = n.order_id WHERE ' . implode(' AND ', $notesWhere)
            . ' ORDER BY n.created_at DESC LIMIT 100',
            $notesParams
        );

        AuditLog::record('messages_searched', 'staff_message', null, null, [
            'author' => $author, 'date' => $date, 'order' => $orderNumber,
        ]);
        return ['messages' => $messages, 'handovers' => $handovers, 'reports' => $reports, 'notes' => $notes];
    }

    /** Which staff member is on which screen right now (COM-07). */
    public static function presence(): array
    {
        return Database::fetchAll(
            "SELECT u.full_name, u.role, s.screen, s.last_activity_at, s.ip_address
             FROM sessions s JOIN users u ON u.id = s.user_id
             WHERE s.revoked_at IS NULL AND u.role <> 'customer'
               AND s.last_activity_at >= ?
             ORDER BY u.role, u.full_name",
            [\App\Core\Clock::addMinutes(-15)]
        );
    }
}
