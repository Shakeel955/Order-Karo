<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;
use App\Core\Settings;

/**
 * Group orders (P4-GRP-01 to 06): a host starts a group at a table, members
 * join with a code and add items to their own part, each pays their own
 * share from their wallet, and each paid share becomes its own order.
 */
final class GroupOrderService
{
    public static function create(array $host, ?string $tableNumber): array
    {
        $table = null;
        if ($tableNumber !== null && trim($tableNumber) !== '') {
            $table = Database::fetch('SELECT * FROM cafe_tables WHERE number = ? AND is_active = TRUE', [trim($tableNumber)])
                ?? throw new DomainException('Table ' . trim($tableNumber) . ' is not an active table.');
        }
        return Database::transaction(function () use ($host, $table): array {
            do {
                $code = strtoupper(substr(random_token(4), 0, 6));
            } while (Database::exists('SELECT 1 FROM group_carts WHERE join_code = ?', [$code]));
            $id = Database::insert('group_carts', [
                'public_id' => random_token(16),
                'join_code' => $code,
                'host_user_id' => (int) $host['id'],
                'table_id' => $table['id'] ?? null,
                'table_number' => $table['number'] ?? null,
                'status' => 'open',
                'last_activity_at' => now_utc(),
                'created_at' => now_utc(),
            ]);
            Database::insertNoId('group_members', [
                'group_id' => $id, 'user_id' => (int) $host['id'], 'joined_at' => now_utc(),
            ]);
            AuditLog::record('group_created', 'group', $id, null, [
                'join_code' => $code, 'table_number' => $table['number'] ?? null,
            ]);
            return self::detail($id);
        });
    }

    public static function join(array $user, string $code): array
    {
        $group = Database::fetch('SELECT * FROM group_carts WHERE join_code = ?', [strtoupper(trim($code))])
            ?? throw new DomainException('That group join code does not exist.');
        if ($group['status'] !== 'open') {
            throw new DomainException('That group order is closed.');
        }
        $already = Database::exists(
            'SELECT 1 FROM group_members WHERE group_id = ? AND user_id = ?',
            [(int) $group['id'], (int) $user['id']]
        );
        if (!$already) {
            $count = (int) Database::value('SELECT COUNT(*) FROM group_members WHERE group_id = ?', [(int) $group['id']]);
            if ($count >= Settings::int('group_member_limit')) {
                throw new DomainException('This group is full (' . Settings::int('group_member_limit') . ' members).');
            }
            Database::insertNoId('group_members', [
                'group_id' => (int) $group['id'], 'user_id' => (int) $user['id'], 'joined_at' => now_utc(),
            ]);
            self::touch((int) $group['id']);
            AuditLog::record('group_joined', 'group', (int) $group['id']);
        }
        return self::detail((int) $group['id']);
    }

    public static function detail(int $groupId): array
    {
        $group = Database::fetch(
            'SELECT g.*, h.full_name AS host_name FROM group_carts g
             JOIN users h ON h.id = g.host_user_id WHERE g.id = ?',
            [$groupId]
        ) ?? throw new DomainException('That group order does not exist.');
        $members = Database::fetchAll(
            'SELECT m.*, u.full_name, u.student_id FROM group_members m
             JOIN users u ON u.id = m.user_id WHERE m.group_id = ? ORDER BY m.joined_at',
            [$groupId]
        );
        foreach ($members as &$member) {
            $member['items'] = Database::fetchAll(
                'SELECT gi.*, mi.name, mi.price_paisa FROM group_items gi
                 JOIN menu_items mi ON mi.id = gi.menu_item_id
                 WHERE gi.group_id = ? AND gi.user_id = ? ORDER BY gi.id',
                [$groupId, (int) $member['user_id']]
            );
            $member['share_paisa'] = 0;
            foreach ($member['items'] as $item) {
                $member['share_paisa'] += (int) $item['unit_paisa'] * (int) $item['quantity'];
            }
        }
        unset($member);
        $group['members'] = $members;
        return $group;
    }

    public static function byPublicId(string $publicId): ?array
    {
        $row = Database::fetch('SELECT id FROM group_carts WHERE public_id = ?', [$publicId]);
        return $row === null ? null : self::detail((int) $row['id']);
    }

    public static function myGroups(int $userId): array
    {
        return Database::fetchAll(
            'SELECT g.*, h.full_name AS host_name,
                    (SELECT COUNT(*) FROM group_members m WHERE m.group_id = g.id) AS member_count
             FROM group_carts g JOIN users h ON h.id = g.host_user_id
             JOIN group_members mine ON mine.group_id = g.id AND mine.user_id = ?
             ORDER BY g.created_at DESC LIMIT 50',
            [$userId]
        );
    }

    private static function openGroupForMember(int $groupId, array $user): array
    {
        $group = Database::fetch('SELECT * FROM group_carts WHERE id = ?', [$groupId])
            ?? throw new DomainException('That group order does not exist.');
        if ($group['status'] !== 'open') {
            throw new DomainException('That group order is closed.');
        }
        if (!Database::exists(
            'SELECT 1 FROM group_members WHERE group_id = ? AND user_id = ?',
            [$groupId, (int) $user['id']]
        )) {
            throw new DomainException('Join the group first with its code.');
        }
        $member = Database::fetch(
            'SELECT * FROM group_members WHERE group_id = ? AND user_id = ?',
            [$groupId, (int) $user['id']]
        );
        if ($member['payment_status'] === 'paid') {
            throw new DomainException('Your share is already paid and sent to the kitchen.');
        }
        return $group;
    }

    public static function addItem(array $user, int $groupId, int $menuItemId, array $optionIds, int $quantity, ?string $note): array
    {
        self::openGroupForMember($groupId, $user);
        $item = MenuService::itemForSale($menuItemId)
            ?? throw new DomainException('That item is not on the menu.');
        if (MenuService::isSoldOut($item)) {
            throw new DomainException($item['name'] . ' is sold out.');
        }
        [, $optionsPaisa] = MenuService::resolveOptions($item, $optionIds);
        $quantity = max(1, min(CartService::MAX_QUANTITY, $quantity));
        Database::insert('group_items', [
            'group_id' => $groupId,
            'user_id' => (int) $user['id'],
            'menu_item_id' => $menuItemId,
            'quantity' => $quantity,
            'option_ids' => implode(',', array_map('intval', $optionIds)),
            'note' => trim((string) $note) ?: null,
            'unit_paisa' => (int) $item['price_paisa'] + $optionsPaisa,
            'created_at' => now_utc(),
            'updated_at' => now_utc(),
        ]);
        self::touch($groupId);
        Events::push('group.changed', ['group_id' => $groupId], 'staff');
        return self::detail($groupId);
    }

    /** A member can edit only their own items (P4-GRP-02). */
    public static function removeItem(array $user, int $groupId, int $groupItemId): array
    {
        self::openGroupForMember($groupId, $user);
        $deleted = Database::run(
            'DELETE FROM group_items WHERE id = ? AND group_id = ? AND user_id = ?',
            [$groupItemId, $groupId, (int) $user['id']]
        )->rowCount();
        if ($deleted === 0) {
            throw new DomainException('That item is not yours to remove.');
        }
        self::touch($groupId);
        return self::detail($groupId);
    }

    /**
     * Pays the member's own share from their wallet (P4-GRP-03). The share
     * becomes its own order linked to the group (P4-GRP-05).
     */
    public static function payShare(array $user, int $groupId): array
    {
        $group = self::openGroupForMember($groupId, $user);
        $items = Database::fetchAll(
            'SELECT * FROM group_items WHERE group_id = ? AND user_id = ? ORDER BY id',
            [$groupId, (int) $user['id']]
        );
        if ($items === []) {
            throw new DomainException('Add at least one item to your part of the group order first.');
        }
        $lines = [];
        foreach ($items as $row) {
            $item = MenuService::itemForSale((int) $row['menu_item_id']);
            if ($item === null || MenuService::isSoldOut($item)) {
                throw new DomainException('One item in your share is no longer available. Remove it and try again.');
            }
            [$options, $optionsPaisa] = MenuService::resolveOptions(
                $item,
                array_values(array_filter(array_map('intval', explode(',', (string) $row['option_ids']))))
            );
            $lines[] = [
                'item' => $item,
                'quantity' => (int) $row['quantity'],
                'note' => $row['note'],
                'options' => $options,
                'options_paisa' => $optionsPaisa,
            ];
        }
        [$order] = OrderService::placeGroupShare($user, $group, $lines);
        Database::update('group_members', [
            'payment_status' => 'paid',
            'paid_order_id' => (int) $order['id'],
        ], ['group_id' => $groupId, 'user_id' => (int) $user['id']]);
        self::touch($groupId);
        AuditLog::record('group_share_paid', 'group', $groupId, null, [
            'order_number' => $order['number'], 'total_paisa' => (int) $order['total_paisa'],
        ]);
        return $order;
    }

    /** Host closes: unpaid shares are removed and members told (P4-GRP-04). */
    public static function close(array $host, int $groupId): array
    {
        $group = Database::fetch('SELECT * FROM group_carts WHERE id = ?', [$groupId])
            ?? throw new DomainException('That group order does not exist.');
        if ((int) $group['host_user_id'] !== (int) $host['id']) {
            throw new DomainException('Only the host can close the group order.');
        }
        return self::closeGroup($group, $host);
    }

    private static function closeGroup(array $group, ?array $actor): array
    {
        if ($group['status'] !== 'open') {
            return self::detail((int) $group['id']);
        }
        return Database::transaction(function () use ($group, $actor): array {
            $unpaid = Database::fetchAll(
                "SELECT * FROM group_members WHERE group_id = ? AND payment_status = 'unpaid'",
                [(int) $group['id']]
            );
            foreach ($unpaid as $member) {
                $hasItems = Database::exists(
                    'SELECT 1 FROM group_items WHERE group_id = ? AND user_id = ?',
                    [(int) $group['id'], (int) $member['user_id']]
                );
                Database::run(
                    "UPDATE group_members SET payment_status = 'removed' WHERE group_id = ? AND user_id = ?",
                    [(int) $group['id'], (int) $member['user_id']]
                );
                if ($hasItems) {
                    NotificationService::notifyUser(
                        (int) $member['user_id'], 'group_closed',
                        'Group order closed',
                        'The host closed the group order. Your unpaid items were removed and were not sent to the kitchen.',
                        '/groups',
                        'group-closed:' . $group['id'] . ':' . $member['user_id']
                    );
                }
            }
            Database::update('group_carts', [
                'status' => 'closed', 'closed_at' => now_utc(), 'last_activity_at' => now_utc(),
            ], ['id' => (int) $group['id']]);
            AuditLog::record('group_closed', 'group', (int) $group['id'], null, [
                'unpaid_removed' => count($unpaid),
            ], $actor === null ? ['id' => null, 'name' => 'System', 'role' => 'system'] : null);
            Events::push('group.changed', ['group_id' => (int) $group['id']], 'staff');
            return self::detail((int) $group['id']);
        });
    }

    /** Groups close by themselves after inactivity (P4-GRP-06). */
    public static function autoCloseIdle(): int
    {
        $rows = Database::fetchAll(
            "SELECT * FROM group_carts WHERE status = 'open' AND last_activity_at < ? LIMIT 50",
            [\App\Core\Clock::addMinutes(-Settings::int('group_idle_minutes'))]
        );
        foreach ($rows as $group) {
            self::closeGroup($group, null);
        }
        return count($rows);
    }

    private static function touch(int $groupId): void
    {
        Database::update('group_carts', ['last_activity_at' => now_utc()], ['id' => $groupId]);
    }
}
