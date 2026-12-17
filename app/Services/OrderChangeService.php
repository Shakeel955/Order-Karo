<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;

/**
 * Changes to an order after it was placed.
 *
 *  - Customer, before the cafe confirms the order (Placed / Awaiting payment):
 *    items can be added, removed or changed in place from the phone. The bill
 *    and any waiting payment attempt follow.
 *  - Once confirmed (paid, in the kitchen) the customer can no longer change
 *    it. The Order Taker or an Admin adds items as a linked add-on order that
 *    is paid like any other, and removes items with an item refund. Paid
 *    orders are never edited in place: stock, the cash drawer and revenue all
 *    depend on the paid amount staying exactly what was taken.
 */
final class OrderChangeService
{
    public const ADDON_PREFIX = 'Add-on to ';

    /** Paid orders still open for an add-on. */
    private const ADDON_STATUSES = ['confirmed', 'preparing', 'ready'];

    /** Why this order cannot be edited in place, or null when it can. */
    public static function editBlocker(array $order): ?string
    {
        if (!in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
            return 'This order is ' . status_label($order['status']) . ', so its items cannot be changed here.';
        }
        if (PaymentService::paidPayment((int) $order['id']) !== null) {
            return 'This order is already paid.';
        }
        $busy = (int) Database::value(
            "SELECT COUNT(*) FROM payments WHERE order_id = ? AND status IN ('submitted', 'pending_verification')",
            [(int) $order['id']]
        );
        if ($busy > 0) {
            return 'Your payment is being checked. You can change items once it is confirmed or declined.';
        }
        if (!empty($order['promo_code_id']) || (int) ($order['loyalty_points_redeemed'] ?? 0) > 0) {
            return 'This order uses a promo code or loyalty points, so it cannot be edited. Cancel it and order again.';
        }
        return null;
    }

    public static function canEdit(array $order): bool
    {
        return self::editBlocker($order) === null;
    }

    /** True when the customer can add more items to this order from the phone. */
    public static function canAddMore(array $order): bool
    {
        return self::canEdit($order);
    }

    /** Staff (Order Taker or Admin) can add items to a paid order that is still open. */
    public static function staffCanAdd(array $order): bool
    {
        return !self::isAddOn($order) && in_array($order['status'], self::ADDON_STATUSES, true);
    }

    public static function isAddOn(array $order): bool
    {
        return str_starts_with((string) ($order['customer_note'] ?? ''), self::ADDON_PREFIX);
    }

    /** Note stored on an add-on order. */
    public static function addOnNote(array $parent, ?string $extra = null): string
    {
        $note = self::ADDON_PREFIX . $parent['number'];
        $extra = trim((string) $extra);
        return $extra === '' ? $note : mb_substr($note . ' · ' . $extra, 0, 300);
    }

    /** The customer's own order, or an error. */
    public static function ownOrder(array $customer, string $publicId): array
    {
        $order = OrderService::byPublicId($publicId);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $customer['id']) {
            throw new DomainException('That order does not exist.');
        }
        return $order;
    }

    /** Add-on orders placed against $order, oldest first. */
    public static function addOns(array $order): array
    {
        if (self::isAddOn($order)) {
            return [];
        }
        return Database::fetchAll(
            "SELECT * FROM orders WHERE order_date = ?
             AND (customer_note = ? OR customer_note LIKE ?) AND id <> ?
             ORDER BY id",
            [
                $order['order_date'],
                self::ADDON_PREFIX . $order['number'],
                self::ADDON_PREFIX . $order['number'] . ' · %',
                (int) $order['id'],
            ]
        );
    }

    /** The order an add-on belongs to, if it is still there. */
    public static function parentOf(array $order): ?array
    {
        if (!self::isAddOn($order)) {
            return null;
        }
        $number = trim(explode(' · ', substr((string) $order['customer_note'], strlen(self::ADDON_PREFIX)))[0]);
        return Database::fetch(
            'SELECT * FROM orders WHERE order_date = ? AND number = ?',
            [$order['order_date'], $number]
        );
    }

    // ---------- Changes to an order that is not paid yet ----------

    /** Sets a line's quantity. Zero removes it. Returns the updated order. */
    public static function setQuantity(array $customer, string $publicId, int $itemId, int $quantity): array
    {
        if ($quantity < 0 || $quantity > 20) {
            throw new DomainException('Choose a quantity between 1 and 20, or remove the item.');
        }
        return Database::transaction(function () use ($customer, $publicId, $itemId, $quantity): array {
            $order = self::lockedOwnOrder($customer, $publicId);
            self::assertEditable($order);
            $item = Database::fetch('SELECT * FROM order_items WHERE id = ? AND order_id = ?', [$itemId, (int) $order['id']]);
            if ($item === null) {
                throw new DomainException('That item is not on this order.');
            }
            $count = (int) Database::value('SELECT COUNT(*) FROM order_items WHERE order_id = ?', [(int) $order['id']]);
            if ($quantity === 0) {
                if ($count <= 1) {
                    throw new DomainException('An order needs at least one item. Cancel the order instead.');
                }
                Database::run('DELETE FROM order_item_options WHERE order_item_id = ?', [$itemId]);
                Database::run('DELETE FROM order_items WHERE id = ?', [$itemId]);
                $what = 'Removed ' . $item['name'];
            } else {
                if ($quantity > (int) $item['quantity']) {
                    self::assertStockFor($item, $quantity - (int) $item['quantity']);
                }
                Database::update('order_items', [
                    'quantity' => $quantity,
                    'line_total_paisa' => ((int) $item['unit_price_paisa'] + (int) $item['options_paisa']) * $quantity,
                ], ['id' => $itemId]);
                $what = $item['name'] . ': ' . $item['quantity'] . ' → ' . $quantity;
            }
            return self::finish($order, $customer, $what);
        });
    }

    /** Moves everything in the cart onto an order that is not paid yet. */
    public static function addCartToOrder(array $customer, string $publicId): array
    {
        $cart = CartService::cart((int) $customer['id']);
        if ($cart['lines'] === []) {
            throw new DomainException('Your cart is empty. Add something from the menu first.');
        }
        $problems = CartService::checkoutProblems((int) $customer['id']);
        if ($problems !== []) {
            throw new DomainException($problems[0]['message']);
        }
        [$lines, , $stockLines] = OrderService::linesFromCart($cart);
        StockService::assertCovered($stockLines);
        $order = Database::transaction(function () use ($customer, $publicId, $lines): array {
            $order = self::lockedOwnOrder($customer, $publicId);
            self::assertEditable($order);
            $next = (int) Database::value('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM order_items WHERE order_id = ?', [(int) $order['id']]);
            OrderService::insertLines((int) $order['id'], $lines, $next);
            $names = array_map(fn (array $l) => ($l['quantity'] ?? 1) . ' × ' . ($l['name'] ?? $l['item']['name']), $lines);
            return self::finish($order, $customer, 'Added ' . implode(', ', $names));
        });
        CartService::empty((int) $customer['id']);
        return $order;
    }

    // ---------- Staff: paid orders ----------

    /**
     * Order Taker or Admin adds items to a paid, open order. The items become a
     * linked add-on order at the same table, paid in the usual way (cash at the
     * counter, or confirmed by an Admin). Returns the new order.
     */
    public static function staffAddOn(array $actor, array $parent, array $lines, ?string $note = null): array
    {
        if (!in_array($actor['role'] ?? '', ['order_taker', 'admin'], true)) {
            throw new DomainException('Only the counter or an Admin can change a confirmed order.');
        }
        if (!self::staffCanAdd($parent)) {
            throw new DomainException('Order ' . $parent['number'] . ' is ' . status_label($parent['status'])
                . ', so items cannot be added to it. Place a new order instead.');
        }
        $studentId = empty($parent['customer_user_id']) ? null : Database::value(
            'SELECT student_id FROM users WHERE id = ?', [(int) $parent['customer_user_id']]
        );
        [$order] = OrderService::placeCounterOrder(
            $actor, $lines, $parent['customer_name'] ?? null, $studentId ?: null,
            $parent['table_number'] ?? null, self::addOnNote($parent, $note)
        );
        AuditLog::record('order_add_on_created', 'order', (int) $parent['id'], null, [
            'parent' => $parent['number'], 'add_on' => $order['number'], 'total_paisa' => (int) $order['total_paisa'],
        ]);
        return $order;
    }

    // ---------- Internals ----------

    private static function lockedOwnOrder(array $customer, string $publicId): array
    {
        $order = self::ownOrder($customer, $publicId);
        Database::fetch('SELECT id FROM orders WHERE id = ? FOR UPDATE', [(int) $order['id']]);
        return OrderService::byId((int) $order['id']);
    }

    private static function assertEditable(array $order): void
    {
        $blocker = self::editBlocker($order);
        if ($blocker !== null) {
            throw new DomainException($blocker);
        }
    }

    private static function assertStockFor(array $item, int $extraQuantity): void
    {
        $line = [
            'menu_item_id' => $item['menu_item_id'] === null ? null : (int) $item['menu_item_id'],
            'quantity' => $extraQuantity,
            'option_ids' => [],
            'combo_snapshot' => !empty($item['combo_snapshot']) ? json_decode((string) $item['combo_snapshot'], true) : null,
        ];
        StockService::assertCovered([$line]);
    }

    /** Re-prices the order from its lines and updates any waiting payment. */
    private static function finish(array $order, array $customer, string $what): array
    {
        $rows = Database::fetchAll(
            'SELECT oi.*, mi.category_id FROM order_items oi
             LEFT JOIN menu_items mi ON mi.id = oi.menu_item_id
             WHERE oi.order_id = ? ORDER BY oi.sort_order, oi.id',
            [(int) $order['id']]
        );
        $pricingLines = array_map(fn (array $row) => [
            'menu_item_id' => $row['menu_item_id'] === null ? null : (int) $row['menu_item_id'],
            'category_id' => $row['category_id'] === null ? null : (int) $row['category_id'],
            'quantity' => (int) $row['quantity'],
            'unit_paisa' => (int) $row['unit_price_paisa'] + (int) $row['options_paisa'],
            'line_total_paisa' => (int) $row['line_total_paisa'],
        ], $rows);
        $pricing = PricingService::quote($pricingLines, $customer);
        $now = now_utc();
        $before = (int) $order['total_paisa'];
        Database::update('orders', [
            'subtotal_paisa' => $pricing['subtotal_paisa'],
            'discount_paisa' => $pricing['discount_paisa'],
            'tax_paisa' => $pricing['tax_paisa'],
            'total_paisa' => $pricing['total_paisa'],
            'happy_hour_discount_paisa' => $pricing['happy_hour_discount_paisa'],
            'account_discount_paisa' => $pricing['account_discount_paisa'],
            'tax_rate_bp' => $pricing['tax_rate_bp'],
            'prices_include_tax' => $pricing['prices_include_tax'],
            'updated_at' => $now,
        ], ['id' => (int) $order['id']]);
        // A waiting payment (cash at the counter, a transfer not yet sent) must ask for the new amount.
        Database::run(
            "UPDATE payments SET amount_paisa = ?, updated_at = ? WHERE order_id = ? AND status = 'pending' AND purpose = 'order'",
            [$pricing['total_paisa'], $now, (int) $order['id']]
        );
        Database::insert('order_status_history', [
            'order_id' => (int) $order['id'],
            'order_item_id' => null,
            'from_status' => $order['status'],
            'to_status' => $order['status'],
            'actor_user_id' => (int) $customer['id'],
            'actor_name' => $customer['full_name'],
            'actor_role' => 'customer',
            'reason' => mb_substr('Items changed by customer: ' . $what, 0, 250),
            'created_at' => $now,
        ]);
        AuditLog::record('order_items_changed_by_customer', 'order', (int) $order['id'],
            ['total_paisa' => $before], ['total_paisa' => $pricing['total_paisa'], 'change' => $what, 'number' => $order['number']]);
        $fresh = OrderService::byId((int) $order['id']);
        Events::orderChanged($fresh);
        return $fresh;
    }
}
