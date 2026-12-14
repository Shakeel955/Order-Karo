<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;

/**
 * Combos, promo codes and happy-hour pricing (P4-PRM-01 to 05).
 */
final class PromoService
{
    // ---------- Combos ----------

    public static function combos(bool $includeInactive = false): array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM combos ' . ($includeInactive ? '' : 'WHERE is_active = TRUE') . ' ORDER BY sort_order, name'
        );
        foreach ($rows as &$row) {
            $row['components'] = self::comboComponents((int) $row['id']);
        }
        unset($row);
        return $rows;
    }

    public static function combo(int $id): ?array
    {
        $row = Database::fetch('SELECT * FROM combos WHERE id = ?', [$id]);
        if ($row !== null) {
            $row['components'] = self::comboComponents($id);
        }
        return $row;
    }

    public static function comboComponents(int $comboId): array
    {
        return Database::fetchAll(
            'SELECT ci.*, mi.name AS item_name, mi.price_paisa AS item_price_paisa,
                    c.name AS category_name
             FROM combo_items ci
             LEFT JOIN menu_items mi ON mi.id = ci.menu_item_id
             LEFT JOIN menu_categories c ON c.id = ci.category_id
             WHERE ci.combo_id = ? ORDER BY ci.id',
            [$comboId]
        );
    }

    /**
     * $components: [['menu_item_id'=>id,'quantity'=>n] | ['category_id'=>id,'choice_count'=>n], ...]
     */
    public static function saveCombo(array $input, array $components, ?int $id, array $actor): int
    {
        $name = trim((string) ($input['name'] ?? ''));
        $price = (int) ($input['price_paisa'] ?? -1);
        if ($name === '') {
            throw new DomainException('Give the combo a name.');
        }
        if ($price < 0) {
            throw new DomainException('Set the bundle price for ' . $name . '.');
        }
        if ($components === []) {
            throw new DomainException('A combo needs at least one item or category choice.');
        }
        foreach ($components as $component) {
            if (empty($component['menu_item_id']) && empty($component['category_id'])) {
                throw new DomainException('Each combo line must be an item or a category choice.');
            }
            if (!empty($component['menu_item_id'])
                && !Database::exists('SELECT 1 FROM menu_items WHERE id = ?', [(int) $component['menu_item_id']])) {
                throw new DomainException('One combo item does not exist.');
            }
            if (!empty($component['category_id'])
                && !Database::exists('SELECT 1 FROM menu_categories WHERE id = ?', [(int) $component['category_id']])) {
                throw new DomainException('One combo category does not exist.');
            }
        }
        return Database::transaction(function () use ($input, $components, $id, $actor, $name, $price): int {
            $fields = [
                'name' => $name,
                'name_ur' => trim((string) ($input['name_ur'] ?? '')) ?: null,
                'description' => trim((string) ($input['description'] ?? '')) ?: null,
                'description_ur' => trim((string) ($input['description_ur'] ?? '')) ?: null,
                'price_paisa' => $price,
                'is_active' => !isset($input['is_active']) || !empty($input['is_active']),
                'sort_order' => (int) ($input['sort_order'] ?? 0),
                'updated_at' => now_utc(),
            ];
            if ($id === null) {
                $id = Database::insert('combos', $fields + [
                    'created_by' => (int) $actor['id'], 'created_at' => now_utc(),
                ]);
            } else {
                Database::update('combos', $fields, ['id' => $id]);
                Database::delete('combo_items', ['combo_id' => $id]);
            }
            foreach ($components as $component) {
                Database::insert('combo_items', [
                    'combo_id' => $id,
                    'menu_item_id' => !empty($component['menu_item_id']) ? (int) $component['menu_item_id'] : null,
                    'category_id' => !empty($component['category_id']) ? (int) $component['category_id'] : null,
                    'quantity' => max(1, (int) ($component['quantity'] ?? 1)),
                    'choice_count' => max(0, (int) ($component['choice_count'] ?? 0)),
                ]);
            }
            AuditLog::record('combo_saved', 'combo', $id, null, ['name' => $name, 'price_paisa' => $price]);
            return $id;
        });
    }

    public static function setComboActive(int $id, bool $active, array $actor): void
    {
        Database::update('combos', ['is_active' => $active, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'combo_restored' : 'combo_deactivated', 'combo', $id);
    }

    /**
     * Resolves a combo purchase to concrete components.
     * $choices: [category_id => [menu_item_id, ...]] for choice lines.
     * Returns snapshot [['menu_item_id','name','quantity'], ...].
     */
    public static function resolveCombo(int $comboId, array $choices = []): array
    {
        $combo = self::combo($comboId);
        if ($combo === null || (int) $combo['is_active'] !== 1) {
            throw new DomainException('That combo is not available.');
        }
        $snapshot = [];
        foreach ($combo['components'] as $component) {
            if (!empty($component['menu_item_id'])) {
                $item = MenuService::itemForSale((int) $component['menu_item_id']);
                if ($item === null || MenuService::isSoldOut($item)) {
                    throw new DomainException(($component['item_name'] ?? 'An item') . ' in this combo is sold out.');
                }
                $snapshot[] = [
                    'menu_item_id' => (int) $item['id'],
                    'name' => $item['name'],
                    'quantity' => (int) $component['quantity'],
                ];
                continue;
            }
            $categoryId = (int) $component['category_id'];
            $needed = max(1, (int) $component['choice_count']);
            $chosen = array_values(array_filter(array_map('intval', (array) ($choices[$categoryId] ?? $choices[(string) $categoryId] ?? []))));
            if (count($chosen) !== $needed) {
                throw new DomainException(
                    'Choose ' . $needed . ' item' . ($needed === 1 ? '' : 's') . ' from '
                    . ($component['category_name'] ?? 'the category') . ' for this combo.'
                );
            }
            foreach ($chosen as $itemId) {
                $item = MenuService::itemForSale($itemId);
                if ($item === null || (int) $item['category_id'] !== $categoryId || MenuService::isSoldOut($item)) {
                    throw new DomainException('One chosen combo item is not available from that category.');
                }
                $snapshot[] = [
                    'menu_item_id' => (int) $item['id'],
                    'name' => $item['name'],
                    'quantity' => 1,
                ];
            }
        }
        return $snapshot;
    }

    // ---------- Promo codes ----------

    public static function promos(bool $includeInactive = false): array
    {
        return Database::fetchAll(
            'SELECT p.*, mi.name AS item_name, c.name AS category_name,
                    (SELECT COUNT(*) FROM promo_uses u WHERE u.promo_code_id = p.id) AS use_count,
                    (SELECT COALESCE(SUM(u.discount_paisa), 0) FROM promo_uses u WHERE u.promo_code_id = p.id) AS discount_total
             FROM promo_codes p
             LEFT JOIN menu_items mi ON mi.id = p.menu_item_id
             LEFT JOIN menu_categories c ON c.id = p.category_id '
            . ($includeInactive ? '' : 'WHERE p.is_active = TRUE')
            . ' ORDER BY p.code'
        );
    }

    public static function savePromo(array $input, ?int $id, array $actor): int
    {
        $code = strtoupper(trim((string) ($input['code'] ?? '')));
        $kind = (string) ($input['kind'] ?? '');
        $value = (int) ($input['value'] ?? 0);
        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
            throw new DomainException('Promo code must be 3 to 40 letters, numbers, dashes or underscores.');
        }
        if (!in_array($kind, ['percent', 'fixed'], true) || $value <= 0) {
            throw new DomainException('Choose a percentage or fixed discount above zero.');
        }
        if ($kind === 'percent' && $value > 90) {
            throw new DomainException('A percentage promo cannot be more than 90%.');
        }
        $fields = [
            'code' => $code,
            'kind' => $kind,
            'value' => $value,
            'starts_at' => Clock::fromLocalInput($input['starts_at'] ?? null),
            'ends_at' => Clock::fromLocalInput($input['ends_at'] ?? null),
            'total_use_limit' => !empty($input['total_use_limit']) ? (int) $input['total_use_limit'] : null,
            'per_customer_limit' => !empty($input['per_customer_limit']) ? (int) $input['per_customer_limit'] : null,
            'minimum_order_paisa' => max(0, (int) ($input['minimum_order_paisa'] ?? 0)),
            'menu_item_id' => !empty($input['menu_item_id']) ? (int) $input['menu_item_id'] : null,
            'category_id' => !empty($input['category_id']) ? (int) $input['category_id'] : null,
            'combine_with_account_discount' => !empty($input['combine_with_account_discount']),
            'combine_with_happy_hour' => !empty($input['combine_with_happy_hour']),
            'is_active' => !isset($input['is_active']) || !empty($input['is_active']),
            'updated_at' => now_utc(),
        ];
        if ($fields['starts_at'] !== null && $fields['ends_at'] !== null && $fields['ends_at'] <= $fields['starts_at']) {
            throw new DomainException('The promo end must be after its start.');
        }
        return Database::transaction(function () use ($fields, $id, $actor, $code): int {
            if ($id === null) {
                $id = Database::insert('promo_codes', $fields + [
                    'created_by' => (int) $actor['id'], 'created_at' => now_utc(),
                ]);
            } else {
                Database::update('promo_codes', $fields, ['id' => $id]);
            }
            AuditLog::record('promo_saved', 'promo_code', $id, null, ['code' => $code]);
            return $id;
        });
    }

    public static function setPromoActive(int $id, bool $active, array $actor): void
    {
        Database::update('promo_codes', ['is_active' => $active, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'promo_restored' : 'promo_deactivated', 'promo_code', $id);
    }

    /**
     * Validates a code for this cart and returns [promo, discount_paisa].
     * Lines: [['menu_item_id','category_id','line_total_paisa'], ...]
     * Invalid, expired or used-up codes are refused with the reason (P4-PRM-02).
     */
    public static function validatePromo(string $code, array $lines, ?int $userId, int $subtotalPaisa): array
    {
        $promo = Database::fetch('SELECT * FROM promo_codes WHERE code = ?', [strtoupper(trim($code))]);
        if ($promo === null || (int) $promo['is_active'] !== 1) {
            throw new DomainException('That promo code is not valid.');
        }
        $now = now_utc();
        if ($promo['starts_at'] !== null && $now < $promo['starts_at']) {
            throw new DomainException('Promo ' . $promo['code'] . ' has not started yet.');
        }
        if ($promo['ends_at'] !== null && $now > $promo['ends_at']) {
            throw new DomainException('Promo ' . $promo['code'] . ' has expired.');
        }
        if ($subtotalPaisa < (int) $promo['minimum_order_paisa']) {
            throw new DomainException(
                'Promo ' . $promo['code'] . ' needs a minimum order of '
                . money($promo['minimum_order_paisa']) . '.'
            );
        }
        if ($promo['total_use_limit'] !== null) {
            $uses = (int) Database::value('SELECT COUNT(*) FROM promo_uses WHERE promo_code_id = ?', [(int) $promo['id']]);
            if ($uses >= (int) $promo['total_use_limit']) {
                throw new DomainException('Promo ' . $promo['code'] . ' has been fully used.');
            }
        }
        if ($promo['per_customer_limit'] !== null && $userId !== null) {
            $uses = (int) Database::value(
                'SELECT COUNT(*) FROM promo_uses WHERE promo_code_id = ? AND user_id = ?',
                [(int) $promo['id'], $userId]
            );
            if ($uses >= (int) $promo['per_customer_limit']) {
                throw new DomainException('You have already used promo ' . $promo['code'] . ' the maximum number of times.');
            }
        }
        $base = $subtotalPaisa;
        if (!empty($promo['menu_item_id']) || !empty($promo['category_id'])) {
            $base = 0;
            foreach ($lines as $line) {
                $matches = (!empty($promo['menu_item_id']) && (int) ($line['menu_item_id'] ?? 0) === (int) $promo['menu_item_id'])
                    || (!empty($promo['category_id']) && (int) ($line['category_id'] ?? 0) === (int) $promo['category_id']);
                if ($matches) {
                    $base += (int) $line['line_total_paisa'];
                }
            }
            if ($base <= 0) {
                throw new DomainException('Promo ' . $promo['code'] . ' does not apply to anything in your cart.');
            }
        }
        $discount = $promo['kind'] === 'percent'
            ? intdiv($base * (int) $promo['value'], 100)
            : min($base, (int) $promo['value']);
        return [$promo, max(0, $discount)];
    }

    public static function recordUse(array $promo, int $orderId, ?int $userId, int $discountPaisa): void
    {
        Database::insertIgnore(
            'promo_uses',
            [
                'promo_code_id' => (int) $promo['id'],
                'order_id' => $orderId,
                'user_id' => $userId,
                'discount_paisa' => $discountPaisa,
                'created_at' => now_utc(),
            ]
        );
    }

    /** Promo report: uses per code and total discount given (P4-PRM-05). */
    public static function report(): array
    {
        return self::promos(true);
    }

    // ---------- Happy hour ----------

    public static function happyHours(bool $includeInactive = false): array
    {
        return Database::fetchAll(
            'SELECT h.*, mi.name AS item_name, c.name AS category_name FROM happy_hours h
             LEFT JOIN menu_items mi ON mi.id = h.menu_item_id
             LEFT JOIN menu_categories c ON c.id = h.category_id '
            . ($includeInactive ? '' : 'WHERE h.is_active = TRUE')
            . ' ORDER BY h.start_time, h.name'
        );
    }

    public static function saveHappyHour(array $input, ?int $id, array $actor): int
    {
        $name = trim((string) ($input['name'] ?? ''));
        $pct = (int) ($input['discount_pct'] ?? 0);
        $start = (string) ($input['start_time'] ?? '');
        $end = (string) ($input['end_time'] ?? '');
        $days = array_values(array_filter(array_map('intval', (array) ($input['days'] ?? [])), fn ($d) => $d >= 0 && $d <= 6));
        if ($name === '' || $pct <= 0 || $pct > 90) {
            throw new DomainException('Give the happy hour a name and a discount of 1 to 90%.');
        }
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) || $end <= $start) {
            throw new DomainException('Happy hour needs a valid start and end time, with end after start.');
        }
        if ($days === []) {
            throw new DomainException('Choose at least one day for the happy hour.');
        }
        if (empty($input['menu_item_id']) && empty($input['category_id'])) {
            throw new DomainException('Choose an item or a category for the happy hour.');
        }
        $fields = [
            'name' => $name,
            'menu_item_id' => !empty($input['menu_item_id']) ? (int) $input['menu_item_id'] : null,
            'category_id' => !empty($input['category_id']) ? (int) $input['category_id'] : null,
            'discount_pct' => $pct,
            'days' => implode(',', $days),
            'start_time' => $start,
            'end_time' => $end,
            'is_active' => !isset($input['is_active']) || !empty($input['is_active']),
            'updated_at' => now_utc(),
        ];
        return Database::transaction(function () use ($fields, $id, $actor, $name): int {
            if ($id === null) {
                $id = Database::insert('happy_hours', $fields + [
                    'created_by' => (int) $actor['id'], 'created_at' => now_utc(),
                ]);
            } else {
                Database::update('happy_hours', $fields, ['id' => $id]);
            }
            AuditLog::record('happy_hour_saved', 'happy_hour', $id, null, ['name' => $name]);
            return $id;
        });
    }

    public static function setHappyHourActive(int $id, bool $active, array $actor): void
    {
        Database::update('happy_hours', ['is_active' => $active, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'happy_hour_restored' : 'happy_hour_deactivated', 'happy_hour', $id);
    }

    /** Discount for lines right now (cafe time). Returns paisa. */
    public static function happyHourDiscount(array $lines, ?\DateTime $localNow = null): int
    {
        $localNow ??= new \DateTime('now', Clock::zone());
        $day = (string) $localNow->format('w');
        $time = $localNow->format('H:i');
        $discount = 0;
        foreach (self::happyHours() as $hour) {
            if (!in_array($day, explode(',', (string) $hour['days']), true)) {
                continue;
            }
            if ($time < $hour['start_time'] || $time >= $hour['end_time']) {
                continue;
            }
            foreach ($lines as $line) {
                $matches = (!empty($hour['menu_item_id']) && (int) ($line['menu_item_id'] ?? 0) === (int) $hour['menu_item_id'])
                    || (!empty($hour['category_id']) && (int) ($line['category_id'] ?? 0) === (int) $hour['category_id']);
                if ($matches) {
                    $discount += intdiv((int) $line['line_total_paisa'] * (int) $hour['discount_pct'], 100);
                }
            }
        }
        return $discount;
    }
}
