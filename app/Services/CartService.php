<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\DomainException;

/**
 * The customer's server-side cart (P1-CART-01 to 06). It survives sign-out, refresh
 * and device change because it lives in the database, not the browser.
 * Each line remembers the unit price (item + options) when it was added, so checkout
 * can re-check prices and ask the customer to accept a change (P1-CART-05).
 */
final class CartService
{
    public const MAX_QUANTITY = 99;

    /** The cart with priced lines and totals. Creates an empty cart on first use. */
    public static function cart(int $userId): array
    {
        $cart = self::ensureCart($userId);
        $lines = self::lines((int) $cart['id']);
        $total = 0;
        $count = 0;
        foreach ($lines as $line) {
            $total += $line['line_total_paisa'];
            $count += (int) $line['quantity'];
        }
        return ['id' => (int) $cart['id'], 'lines' => $lines, 'total_paisa' => $total, 'item_count' => $count];
    }

    /**
     * Hands a guest cart (built before sign-in) over to the account. Lines that are
     * no longer sellable are skipped, never fatal to signing in.
     * Guest line shape: ['menu_item_id'=>int,'option_ids'=>int[],'quantity'=>int,'note'=>?string]
     */
    public static function adopt(int $userId, array $guestCart): int
    {
        $added = 0;
        foreach ($guestCart as $line) {
            if (!is_array($line) || (int) ($line['menu_item_id'] ?? 0) <= 0) {
                continue;
            }
            try {
                self::add(
                    $userId,
                    (int) $line['menu_item_id'],
                    array_map('intval', (array) ($line['option_ids'] ?? [])),
                    (int) ($line['quantity'] ?? 1),
                    isset($line['note']) ? (string) $line['note'] : null
                );
                $added++;
            } catch (DomainException) {
                // Sold out or removed since: skip that line.
            }
        }
        return $added;
    }

    public static function count(int $userId): int
    {
        return (int) Database::value(
            'SELECT COALESCE(SUM(ci.quantity), 0) FROM cart_items ci JOIN carts c ON c.id = ci.cart_id WHERE c.user_id = ?',
            [$userId]
        );
    }

    /**
     * Adds an item with options, quantity and a note. The same item with different
     * options (or a different note) is a separate line (P1-CART-01).
     */
    public static function add(int $userId, int $itemId, array $optionIds = [], int $quantity = 1, ?string $note = null): array
    {
        $item = MenuService::itemForSale($itemId);
        if ($item === null) {
            throw new DomainException('That item is not on the menu.');
        }
        if (MenuService::isSoldOut($item)) {
            throw new DomainException($item['name'] . ' is sold out and cannot be added.');
        }
        $quantity = max(1, min(self::MAX_QUANTITY, $quantity));
        $note = trim((string) $note) ?: null;
        if ($note !== null && mb_strlen($note) > 200) {
            throw new DomainException('The note can be at most 200 characters.');
        }
        [$chosen, $optionsPaisa] = MenuService::resolveOptions($item, $optionIds);
        $unit = (int) $item['price_paisa'] + $optionsPaisa;
        $sortedIds = array_map(fn (array $o) => $o['option_id'], $chosen);
        sort($sortedIds);
        $lineKey = sha1(implode(',', $sortedIds) . '|' . ($note ?? ''));

        $cart = self::ensureCart($userId);
        $existing = Database::fetch(
            'SELECT * FROM cart_items WHERE cart_id = ? AND menu_item_id = ? AND line_key = ?',
            [(int) $cart['id'], $itemId, $lineKey]
        );
        if ($existing !== null) {
            $newQuantity = min(self::MAX_QUANTITY, (int) $existing['quantity'] + $quantity);
            Database::update('cart_items', [
                'quantity' => $newQuantity,
                'added_unit_paisa' => $unit,
                'price_accepted' => true,
                'updated_at' => now_utc(),
            ], ['id' => (int) $existing['id']]);
        } else {
            Database::insert('cart_items', [
                'cart_id' => (int) $cart['id'],
                'menu_item_id' => $itemId,
                'quantity' => $quantity,
                'note' => $note,
                'option_ids' => implode(',', $sortedIds),
                'line_key' => $lineKey,
                'added_unit_paisa' => $unit,
                'price_accepted' => true,
                'created_at' => now_utc(),
                'updated_at' => now_utc(),
            ]);
        }
        Database::update('carts', ['updated_at' => now_utc()], ['id' => (int) $cart['id']]);
        return self::cart($userId);
    }

    /**
     * Adds a combo at its bundle price (P4-PRM-01). $choices maps category id
     * to chosen item ids; $snapshotOverride is used by reorder.
     */
    public static function addCombo(int $userId, int $comboId, array $choices = [], int $quantity = 1, ?string $note = null, ?array $snapshotOverride = null): array
    {
        $combo = PromoService::combo($comboId);
        if ($combo === null || (int) $combo['is_active'] !== 1) {
            throw new DomainException('That combo is not available.');
        }
        $snapshot = $snapshotOverride ?? PromoService::resolveCombo($comboId, $choices);
        if ($snapshotOverride !== null) {
            foreach ($snapshot as $component) {
                $item = MenuService::itemForSale((int) $component['menu_item_id']);
                if ($item === null || MenuService::isSoldOut($item)) {
                    throw new DomainException(($component['name'] ?? 'An item') . ' in this combo is sold out.');
                }
            }
        }
        $quantity = max(1, min(self::MAX_QUANTITY, $quantity));
        $note = trim((string) $note) ?: null;
        $lineKey = sha1('combo:' . $comboId . ':' . json_encode($snapshot) . '|' . ($note ?? ''));
        $cart = self::ensureCart($userId);
        $existing = Database::fetch(
            'SELECT * FROM cart_items WHERE cart_id = ? AND combo_id = ? AND line_key = ?',
            [(int) $cart['id'], $comboId, $lineKey]
        );
        if ($existing !== null) {
            Database::update('cart_items', [
                'quantity' => min(self::MAX_QUANTITY, (int) $existing['quantity'] + $quantity),
                'added_unit_paisa' => (int) $combo['price_paisa'],
                'price_accepted' => true,
                'updated_at' => now_utc(),
            ], ['id' => (int) $existing['id']]);
        } else {
            Database::insert('cart_items', [
                'cart_id' => (int) $cart['id'],
                'menu_item_id' => null,
                'combo_id' => $comboId,
                'combo_choices' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'quantity' => $quantity,
                'note' => $note,
                'option_ids' => '',
                'line_key' => $lineKey,
                'added_unit_paisa' => (int) $combo['price_paisa'],
                'price_accepted' => true,
                'created_at' => now_utc(),
                'updated_at' => now_utc(),
            ]);
        }
        Database::update('carts', ['updated_at' => now_utc()], ['id' => (int) $cart['id']]);
        return self::cart($userId);
    }

    /** Changes quantity and/or options and note of one line (P1-CART-02). Quantity 0 removes it. */
    public static function updateLine(int $userId, int $lineId, ?int $quantity = null, ?array $optionIds = null, ?string $note = null): array
    {
        $line = self::ownedLine($userId, $lineId);
        if ($quantity !== null && $quantity <= 0) {
            Database::delete('cart_items', ['id' => $lineId]);
            return self::cart($userId);
        }
        if (!empty($line['combo_id'])) {
            $combo = PromoService::combo((int) $line['combo_id']);
            if ($combo === null || (int) $combo['is_active'] !== 1) {
                throw new DomainException('That combo is no longer available. Please remove it from your cart.');
            }
            Database::update('cart_items', [
                'quantity' => $quantity === null ? (int) $line['quantity'] : max(1, min(self::MAX_QUANTITY, $quantity)),
                'note' => $note === null ? $line['note'] : (trim($note) ?: null),
                'added_unit_paisa' => (int) $combo['price_paisa'],
                'price_accepted' => true,
                'updated_at' => now_utc(),
            ], ['id' => $lineId]);
            return self::cart($userId);
        }
        $item = MenuService::itemForSale((int) $line['menu_item_id']);
        if ($item === null) {
            throw new DomainException('That item is no longer on the menu. Please remove it from your cart.');
        }
        $optionIds ??= self::optionIdsOf($line);
        $note = $note === null ? $line['note'] : (trim($note) ?: null);
        [$chosen, $optionsPaisa] = MenuService::resolveOptions($item, $optionIds);
        $sortedIds = array_map(fn (array $o) => $o['option_id'], $chosen);
        sort($sortedIds);
        $lineKey = sha1(implode(',', $sortedIds) . '|' . ($note ?? ''));
        $unit = (int) $item['price_paisa'] + $optionsPaisa;
        $newQuantity = $quantity === null ? (int) $line['quantity'] : max(1, min(self::MAX_QUANTITY, $quantity));

        // Editing options can make this line identical to another one: merge them.
        $twin = Database::fetch(
            'SELECT * FROM cart_items WHERE cart_id = ? AND menu_item_id = ? AND line_key = ? AND id <> ?',
            [(int) $line['cart_id'], (int) $line['menu_item_id'], $lineKey, $lineId]
        );
        if ($twin !== null) {
            Database::transaction(function () use ($twin, $lineId, $newQuantity, $unit): void {
                Database::update('cart_items', [
                    'quantity' => min(self::MAX_QUANTITY, (int) $twin['quantity'] + $newQuantity),
                    'added_unit_paisa' => $unit,
                    'price_accepted' => true,
                    'updated_at' => now_utc(),
                ], ['id' => (int) $twin['id']]);
                Database::delete('cart_items', ['id' => $lineId]);
            });
            return self::cart($userId);
        }
        Database::update('cart_items', [
            'quantity' => $newQuantity,
            'note' => $note,
            'option_ids' => implode(',', $sortedIds),
            'line_key' => $lineKey,
            'added_unit_paisa' => $unit,
            'price_accepted' => true,
            'updated_at' => now_utc(),
        ], ['id' => $lineId]);
        return self::cart($userId);
    }

    public static function removeLine(int $userId, int $lineId): array
    {
        self::ownedLine($userId, $lineId);
        Database::delete('cart_items', ['id' => $lineId]);
        return self::cart($userId);
    }

    public static function empty(int $userId): void
    {
        $cart = Database::fetch('SELECT id FROM carts WHERE user_id = ?', [$userId]);
        if ($cart !== null) {
            Database::delete('cart_items', ['cart_id' => (int) $cart['id']]);
        }
    }

    /**
     * Checkout re-check (P1-CART-05): every line is compared with the live menu.
     * Returns problems the customer must resolve: unavailable/sold-out lines and
     * price changes they have not accepted yet.
     */
    public static function checkoutProblems(int $userId): array
    {
        $problems = [];
        foreach (self::cart($userId)['lines'] as $line) {
            if ($line['unavailable']) {
                $problems[] = ['line_id' => (int) $line['id'], 'type' => 'unavailable',
                    'message' => $line['name'] . ' is no longer available. Please remove it.'];
            } elseif ($line['sold_out']) {
                $problems[] = ['line_id' => (int) $line['id'], 'type' => 'sold_out',
                    'message' => $line['name'] . ' just sold out. Please remove it.'];
            } elseif (!empty($line['stock_short'])) {
                $problems[] = ['line_id' => (int) $line['id'], 'type' => 'stock',
                    'message' => 'Not enough stock for ' . $line['name'] . ' right now. Please reduce the quantity or remove it.'];
            } elseif ($line['price_changed']) {
                $problems[] = ['line_id' => (int) $line['id'], 'type' => 'price_changed',
                    'message' => 'The price of ' . $line['name'] . ' changed from ' . money($line['added_unit_paisa'])
                        . ' to ' . money($line['unit_paisa']) . '. Accept the new price or remove it.'];
            }
        }
        return $problems;
    }

    /** The customer accepts the current prices of every line (P1-CART-05). */
    public static function acceptPrices(int $userId): array
    {
        foreach (self::cart($userId)['lines'] as $line) {
            Database::update('cart_items', [
                'added_unit_paisa' => $line['unit_paisa'],
                'price_accepted' => true,
                'updated_at' => now_utc(),
            ], ['id' => (int) $line['id']]);
        }
        return self::cart($userId);
    }

    // ---------- Internals ----------

    private static function ensureCart(int $userId): array
    {
        $cart = Database::fetch('SELECT * FROM carts WHERE user_id = ?', [$userId]);
        if ($cart === null) {
            $id = Database::insert('carts', ['user_id' => $userId, 'created_at' => now_utc(), 'updated_at' => now_utc()]);
            $cart = ['id' => $id, 'user_id' => $userId];
        }
        return $cart;
    }

    private static function ownedLine(int $userId, int $lineId): array
    {
        $line = Database::fetch(
            'SELECT ci.* FROM cart_items ci JOIN carts c ON c.id = ci.cart_id WHERE ci.id = ? AND c.user_id = ?',
            [$lineId, $userId]
        );
        if ($line === null) {
            throw new DomainException('That cart line does not exist.');
        }
        return $line;
    }

    public static function optionIdsOf(array $line): array
    {
        return array_values(array_filter(array_map('intval', explode(',', (string) ($line['option_ids'] ?? '')))));
    }

    /** Lines joined with the live menu item, priced at today's prices. */
    private static function lines(int $cartId): array
    {
        $rows = Database::fetchAll(
            'SELECT ci.*, mi.name, mi.price_paisa, mi.image_path, mi.thumb_path, mi.fulfilment_source,
                    mi.category_id, mi.is_active AS item_active, mi.manual_sold_out, mi.auto_sold_out, mi.availability,
                    c.is_hidden AS category_hidden, c.is_active AS category_active, c.name AS category_name,
                    combo.name AS combo_name, combo.price_paisa AS combo_price_paisa, combo.is_active AS combo_active
             FROM cart_items ci
             LEFT JOIN menu_items mi ON mi.id = ci.menu_item_id
             LEFT JOIN menu_categories c ON c.id = mi.category_id
             LEFT JOIN combos combo ON combo.id = ci.combo_id
             WHERE ci.cart_id = ? ORDER BY ci.id',
            [$cartId]
        );
        $lines = [];
        foreach ($rows as $row) {
            if (!empty($row['combo_id'])) {
                $snapshot = json_decode((string) $row['combo_choices'], true) ?: [];
                $unavailable = $row['combo_name'] === null || (int) $row['combo_active'] !== 1;
                $soldOut = false;
                if (!$unavailable) {
                    foreach ($snapshot as $component) {
                        $componentItem = MenuService::itemForSale((int) $component['menu_item_id']);
                        if ($componentItem === null || MenuService::isSoldOut($componentItem)) {
                            $soldOut = true;
                            break;
                        }
                    }
                }
                $unit = (int) ($row['combo_price_paisa'] ?? 0);
                $row['name'] = $row['combo_name'] ?? 'Combo';
                $row['options'] = [];
                $row['options_paisa'] = 0;
                $row['unit_paisa'] = $unit;
                $row['line_total_paisa'] = $unit * (int) $row['quantity'];
                $row['unavailable'] = $unavailable;
                $row['sold_out'] = $soldOut;
                $row['combo_snapshot'] = $snapshot;
                $row['price_changed'] = !$unavailable && (int) $row['added_unit_paisa'] !== $unit;
                $row['stock_short'] = !$unavailable && !$soldOut && StockService::shortfalls([[
                    'menu_item_id' => null, 'quantity' => (int) $row['quantity'],
                    'option_ids' => [], 'combo_snapshot' => $snapshot,
                ]]) !== [];
                $lines[] = $row;
                continue;
            }
            $item = MenuService::itemForSale((int) $row['menu_item_id']);
            $options = [];
            $optionsPaisa = 0;
            $optionsOk = true;
            if ($item !== null) {
                try {
                    [$options, $optionsPaisa] = MenuService::resolveOptions($item, self::optionIdsOf($row));
                } catch (DomainException) {
                    $optionsOk = false;
                }
            }
            $unit = (int) $row['price_paisa'] + $optionsPaisa;
            $unavailable = $item === null || !$optionsOk;
            $row['options'] = $options;
            $row['options_paisa'] = $optionsPaisa;
            $row['unit_paisa'] = $unit;
            $row['line_total_paisa'] = $unit * (int) $row['quantity'];
            $row['unavailable'] = $unavailable;
            $row['sold_out'] = (bool) ((int) $row['manual_sold_out'] || (int) $row['auto_sold_out']);
            $row['combo_snapshot'] = null;
            // The line remembers the unit price from when it was added (or last
            // accepted at checkout). Any difference now is a change to accept.
            $row['price_changed'] = !$unavailable && (int) $row['added_unit_paisa'] !== $unit;
            $row['stock_short'] = !$unavailable && !$row['sold_out'] && StockService::shortfalls([[
                'menu_item_id' => (int) $row['menu_item_id'],
                'quantity' => (int) $row['quantity'],
                'option_ids' => self::optionIdsOf($row),
            ]]) !== [];
            $lines[] = $row;
        }
        return $lines;
    }
}
