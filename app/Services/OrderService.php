<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;
use App\Core\Settings;

/**
 * Orders and their lifecycle (P1-ORD-01 to 12, P1-KDS-01 to 07, ADO-01 to 08).
 *
 * Lifecycle: placed -> awaiting_payment -> confirmed -> preparing -> ready -> completed,
 * with cancelled reachable before completion. Skipping or reversing a step is rejected
 * (P1-ORD-05); every change is stored with who made it and when (P1-ORD-06).
 * Order items are snapshots: name, price, options and source never change afterwards,
 * even when the menu does (BR-02, BR-17).
 */
final class OrderService
{
    public const STATUSES = ['scheduled', 'placed', 'awaiting_payment', 'confirmed', 'preparing', 'ready', 'completed', 'cancelled', 'refunded'];

    private const TRANSITIONS = [
        'placed' => ['awaiting_payment', 'scheduled', 'cancelled'],
        'awaiting_payment' => ['confirmed', 'scheduled', 'cancelled', 'refunded'],
        'scheduled' => ['confirmed', 'cancelled', 'refunded'],
        'confirmed' => ['preparing', 'ready', 'cancelled', 'refunded'],
        'preparing' => ['ready', 'cancelled', 'refunded'],
        'ready' => ['completed', 'cancelled', 'refunded'],
        'completed' => ['refunded'],
        'cancelled' => [],
        'refunded' => [],
    ];

    // ---------- Placing orders ----------

    /**
     * Customer checkout (P1-ORD-01, P1-CART-05/06, P2-PRE, P3-WAL-04, P4-PRM/LOY).
     * $mode is 'table' or 'counter'. $options: scheduled_for (datetime-local),
     * promo_code, loyalty_points, loyalty_free_item. Returns [order, payment].
     */
    public static function placeFromCart(array $customer, string $mode, ?string $tableNumber, string $paymentMethod, ?string $note = null, array $options = []): array
    {
        RateLimitService::assertCanPlaceOrder($customer);
        $cart = CartService::cart((int) $customer['id']);
        if ($cart['lines'] === []) {
            throw new DomainException('Your cart is empty. Add something from the menu first.');
        }
        $problems = CartService::checkoutProblems((int) $customer['id']);
        if ($problems !== []) {
            throw new DomainException($problems[0]['message']);
        }
        $table = null;
        if ($mode === 'table') {
            $table = self::activeTable($tableNumber);
            if ($table === null) {
                throw new DomainException('Choose your table from the list, or switch to counter collection.');
            }
        } elseif ($mode !== 'counter') {
            throw new DomainException('Choose table service or counter collection.');
        }
        if (!in_array($paymentMethod, PaymentService::METHODS, true)) {
            throw new DomainException('Choose how you will pay.');
        }
        PaymentService::assertMethodEnabled($paymentMethod);

        $scheduledFor = null;
        $queueEntryAt = null;
        if (!empty($options['scheduled_for'])) {
            [$scheduledFor, $queueEntryAt] = self::validatePreorderTime((string) $options['scheduled_for']);
            if ($paymentMethod === 'cash') {
                throw new DomainException('Pre-orders are paid at booking online or by wallet. Cash pre-orders are not allowed.');
            }
        }

        [$lines, $pricingLines, $stockLines] = self::linesFromCart($cart);
        // Refuse when stock cannot cover the order (P2-STK-07); pre-orders are
        // checked at booking and deducted at queue entry (P2-PRE-04).
        StockService::assertCovered($stockLines);

        $pricing = PricingService::quote($pricingLines, $customer, $options);
        if ($paymentMethod === 'wallet' && WalletService::balance((int) $customer['id']) < $pricing['total_paisa']) {
            $balance = WalletService::balance((int) $customer['id']);
            throw new DomainException(
                'Your wallet balance is ' . money($balance) . ' and this order is '
                . money($pricing['total_paisa']) . ' — you are short by '
                . money($pricing['total_paisa'] - $balance)
                . '. Top up your wallet or choose another payment method.'
            );
        }

        $result = Database::transaction(function () use ($customer, $table, $paymentMethod, $note, $lines, $pricing, $scheduledFor, $queueEntryAt): array {
            $result = self::createOrder([
                'customer_user_id' => (int) $customer['id'],
                'customer_name' => $customer['full_name'],
                'channel' => 'app',
                'table' => $table,
                'created_by_user_id' => (int) $customer['id'],
                'payment_method' => $paymentMethod,
                'customer_note' => trim((string) $note) ?: null,
                'pricing' => $pricing,
                'customer' => $customer,
                'scheduled_for' => $scheduledFor,
                'queue_entry_at' => $queueEntryAt,
            ], $lines);
            [$order, $payment] = $result;
            if ($pricing['promo'] !== null) {
                PromoService::recordUse($pricing['promo'], (int) $order['id'], (int) $customer['id'], $pricing['promo_discount_paisa']);
            }
            if ($pricing['loyalty_points_redeemed'] > 0) {
                LoyaltyService::redeem((int) $customer['id'], $pricing['loyalty_points_redeemed'], (int) $order['id'], $customer);
            }
            if ($paymentMethod === 'wallet') {
                $payment = WalletService::payOrder($order, $customer);
                $order = self::byId((int) $order['id']);
            }
            return [$order, $payment];
        });
        CartService::empty((int) $customer['id']);
        return $result;
    }

    /** Pre-order pickup rules (P2-PRE-01): lead time, horizon, opening hours. */
    public static function validatePreorderTime(string $localInput): array
    {
        $scheduledFor = Clock::fromLocalInput($localInput);
        if ($scheduledFor === null) {
            throw new DomainException('Choose a valid pickup time for the pre-order.');
        }
        $minutesAhead = (strtotime($scheduledFor . ' UTC') - time()) / 60;
        $min = Settings::int('preorder_min_minutes');
        $maxHours = Settings::int('preorder_max_hours');
        if ($minutesAhead < $min) {
            throw new DomainException('Pre-orders need a pickup time at least ' . $min . ' minutes ahead.');
        }
        if ($minutesAhead > $maxHours * 60) {
            throw new DomainException('Pre-orders can be booked at most ' . $maxHours . ' hours ahead.');
        }
        $local = (new \DateTime($scheduledFor, new \DateTimeZone('UTC')))->setTimezone(Clock::zone());
        $hours = Settings::get('opening_hours');
        $today = is_array($hours) ? ($hours[(int) $local->format('w')] ?? null) : null;
        if ($today === null) {
            throw new DomainException('The cafe is closed on ' . $local->format('l') . ', so that pickup time is not available.');
        }
        $time = $local->format('H:i');
        if ($time < $today[0] || $time > $today[1]) {
            throw new DomainException(
                'Pickup must be inside opening hours (' . $today[0] . ' to ' . $today[1]
                . ' on ' . $local->format('l') . ').'
            );
        }
        $queueEntryAt = Clock::addMinutes(-Settings::int('preorder_queue_minutes'), $scheduledFor);
        return [$scheduledFor, $queueEntryAt];
    }

    /**
     * Walk-in order at the counter (P1-ORD-02, CTR-01/03/06). Lines come from the
     * counter screen: [['menu_item_id'=>, 'quantity'=>, 'option_ids'=>[], 'note'=>], ...]
     * The student account is optional; channel and taker are always recorded.
     */
    public static function placeCounterOrder(array $taker, array $inputLines, ?string $customerName = null, ?string $studentId = null, ?string $tableNumber = null, ?string $note = null, array $options = []): array
    {
        if ($inputLines === []) {
            throw new DomainException('Add at least one item to the order.');
        }
        $customer = null;
        if ($studentId !== null && trim($studentId) !== '') {
            $customer = Database::fetch(
                "SELECT * FROM users WHERE student_id = ? AND role = 'customer' AND is_active = TRUE",
                [trim($studentId)]
            );
            if ($customer === null) {
                throw new DomainException('No active student account with ID ' . trim($studentId) . '. Check the ID or leave it empty for a walk-in.');
            }
        }
        $table = null;
        if ($tableNumber !== null && trim($tableNumber) !== '') {
            $table = self::activeTable($tableNumber);
            if ($table === null) {
                throw new DomainException('Table ' . trim($tableNumber) . ' is not an active table.');
            }
        }
        $lines = [];
        $pricingLines = [];
        $stockLines = [];
        foreach ($inputLines as $input) {
            if (!empty($input['combo_id'])) {
                $combo = PromoService::combo((int) $input['combo_id']);
                if ($combo === null || (int) $combo['is_active'] !== 1) {
                    throw new DomainException('That combo is not available.');
                }
                $snapshot = PromoService::resolveCombo((int) $input['combo_id'], (array) ($input['choices'] ?? []));
                $quantity = max(1, min(CartService::MAX_QUANTITY, (int) ($input['quantity'] ?? 1)));
                $lines[] = [
                    'item' => null, 'combo_id' => (int) $combo['id'], 'combo_snapshot' => $snapshot,
                    'name' => $combo['name'], 'unit_price_paisa' => (int) $combo['price_paisa'],
                    'fulfilment_source' => 'kitchen', 'quantity' => $quantity,
                    'note' => trim((string) ($input['note'] ?? '')) ?: null,
                    'options' => [], 'options_paisa' => 0,
                ];
                $pricingLines[] = [
                    'menu_item_id' => null, 'category_id' => null, 'quantity' => $quantity,
                    'unit_paisa' => (int) $combo['price_paisa'],
                    'line_total_paisa' => (int) $combo['price_paisa'] * $quantity,
                ];
                $stockLines[] = ['menu_item_id' => null, 'quantity' => $quantity, 'option_ids' => [], 'combo_snapshot' => $snapshot];
                continue;
            }
            $itemId = (int) ($input['menu_item_id'] ?? 0);
            $item = MenuService::itemForSale($itemId, true);
            if ($item === null) {
                throw new DomainException('One of the items is not available at the counter.');
            }
            if (MenuService::isSoldOut($item)) {
                throw new DomainException($item['name'] . ' is sold out.');
            }
            $quantity = max(1, min(CartService::MAX_QUANTITY, (int) ($input['quantity'] ?? 1)));
            [$options, $optionsPaisa] = MenuService::resolveOptions($item, (array) ($input['option_ids'] ?? []));
            $lines[] = [
                'item' => $item,
                'quantity' => $quantity,
                'note' => trim((string) ($input['note'] ?? '')) ?: null,
                'options' => $options,
                'options_paisa' => $optionsPaisa,
            ];
            $pricingLines[] = [
                'menu_item_id' => (int) $item['id'], 'category_id' => (int) $item['category_id'],
                'quantity' => $quantity,
                'unit_paisa' => (int) $item['price_paisa'] + $optionsPaisa,
                'line_total_paisa' => ((int) $item['price_paisa'] + $optionsPaisa) * $quantity,
            ];
            $stockLines[] = [
                'menu_item_id' => (int) $item['id'], 'quantity' => $quantity,
                'option_ids' => array_map('intval', (array) ($input['option_ids'] ?? [])),
            ];
        }
        StockService::assertCovered($stockLines);
        $pricing = PricingService::quote($pricingLines, $customer, $options);
        $result = Database::transaction(function () use ($customer, $customerName, $table, $taker, $note, $lines, $pricing): array {
            $result = self::createOrder([
                'customer_user_id' => $customer === null ? null : (int) $customer['id'],
                'customer_name' => $customer['full_name'] ?? (trim((string) $customerName) ?: 'Walk-in customer'),
                'channel' => 'counter',
                'table' => $table,
                'created_by_user_id' => (int) $taker['id'],
                'payment_method' => 'cash',
                'customer_note' => trim((string) $note) ?: null,
                'pricing' => $pricing,
                'customer' => $customer,
            ], $lines);
            if ($pricing['promo'] !== null) {
                PromoService::recordUse($pricing['promo'], (int) $result[0]['id'],
                    $customer === null ? null : (int) $customer['id'], $pricing['promo_discount_paisa']);
            }
            return $result;
        });
        return $result;
    }

    /** Creates the order, its snapshot lines and a pending payment, in one transaction. */
    private static function createOrder(array $head, array $lines): array
    {
        return Database::transaction(function () use ($head, $lines): array {
            $now = now_utc();
            $subtotal = 0;
            foreach ($lines as $line) {
                $unit = isset($line['unit_price_paisa'])
                    ? (int) $line['unit_price_paisa']
                    : (int) $line['item']['price_paisa'] + (int) $line['options_paisa'];
                $subtotal += $unit * (int) $line['quantity'];
            }
            $pricing = $head['pricing'] ?? null;
            $total = $pricing['total_paisa'] ?? $subtotal;
            $number = self::nextNumber();
            $orderId = Database::insert('orders', [
                'public_id' => random_token(16),
                'number' => $number,
                'order_date' => Clock::today(),
                'customer_user_id' => $head['customer_user_id'],
                'customer_name' => $head['customer_name'],
                'channel' => $head['channel'],
                'table_id' => $head['table']['id'] ?? null,
                'table_number' => $head['table']['number'] ?? null,
                'created_by_user_id' => $head['created_by_user_id'],
                'status' => 'placed',
                'payment_method' => $head['payment_method'],
                'subtotal_paisa' => $pricing['subtotal_paisa'] ?? $subtotal,
                'discount_paisa' => $pricing['discount_paisa'] ?? 0,
                'tax_paisa' => $pricing['tax_paisa'] ?? 0,
                'total_paisa' => $total,
                'scheduled_for' => $head['scheduled_for'] ?? null,
                'queue_entry_at' => $head['queue_entry_at'] ?? null,
                'is_preorder' => !empty($head['scheduled_for']),
                'group_id' => $head['group_id'] ?? null,
                'promo_code_id' => isset($pricing['promo']['id']) ? (int) $pricing['promo']['id'] : null,
                'promo_discount_paisa' => $pricing['promo_discount_paisa'] ?? 0,
                'loyalty_discount_paisa' => $pricing['loyalty_discount_paisa'] ?? 0,
                'loyalty_points_redeemed' => $pricing['loyalty_points_redeemed'] ?? 0,
                'account_discount_paisa' => $pricing['account_discount_paisa'] ?? 0,
                'happy_hour_discount_paisa' => $pricing['happy_hour_discount_paisa'] ?? 0,
                'tax_rate_bp' => $pricing['tax_rate_bp'] ?? 0,
                'prices_include_tax' => !empty($pricing['prices_include_tax']),
                'offline_client_id' => $head['offline_client_id'] ?? null,
                'provisional_number' => $head['provisional_number'] ?? null,
                'customer_note' => $head['customer_note'],
                'placed_at' => $now,
                'expires_at' => Clock::addMinutes(Settings::int('unpaid_expiry_minutes')),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            self::insertLines($orderId, $lines, 0);
            $order = self::byId($orderId);
            self::recordHistory($order, null, 'placed', null);
            // Placed, then straight to Awaiting payment with a pending payment record.
            $payment = PaymentService::createAttempt($order, (string) $head['payment_method']);
            $order = self::transition($order, 'awaiting_payment');
            AuditLog::record('order_placed', 'order', $orderId, null, [
                'number' => $number, 'channel' => $head['channel'],
                'table_number' => $head['table']['number'] ?? null,
                'total_paisa' => $total, 'payment_method' => $head['payment_method'],
            ]);
            Events::orderChanged($order);
            return [$order, $payment];
        });
    }

    /**
     * Turns cart lines into order lines, pricing lines and stock lines.
     * Shared by checkout and by adding items to an open order.
     * @return array{0:array,1:array,2:array}
     */
    public static function linesFromCart(array $cart): array
    {
        $lines = [];
        $pricingLines = [];
        $stockLines = [];
        foreach ($cart['lines'] as $line) {
            if (!empty($line['combo_id'])) {
                $combo = PromoService::combo((int) $line['combo_id']);
                $snapshot = json_decode((string) $line['combo_choices'], true) ?: [];
                $lines[] = [
                    'item' => null,
                    'combo_id' => (int) $line['combo_id'],
                    'combo_snapshot' => $snapshot,
                    'name' => $combo['name'] ?? $line['name'],
                    'unit_price_paisa' => (int) $line['unit_paisa'],
                    'fulfilment_source' => 'kitchen',
                    'quantity' => (int) $line['quantity'],
                    'note' => $line['note'],
                    'options' => [],
                    'options_paisa' => 0,
                ];
                $pricingLines[] = [
                    'menu_item_id' => null, 'category_id' => null,
                    'quantity' => (int) $line['quantity'],
                    'unit_paisa' => (int) $line['unit_paisa'],
                    'line_total_paisa' => (int) $line['line_total_paisa'],
                ];
                $stockLines[] = [
                    'menu_item_id' => null, 'quantity' => (int) $line['quantity'],
                    'option_ids' => [], 'combo_snapshot' => $snapshot,
                ];
                continue;
            }
            $item = MenuService::itemForSale((int) $line['menu_item_id']);
            $lines[] = [
                'item' => $item,
                'quantity' => (int) $line['quantity'],
                'note' => $line['note'],
                'options' => $line['options'],
                'options_paisa' => $line['options_paisa'],
            ];
            $pricingLines[] = [
                'menu_item_id' => (int) $item['id'],
                'category_id' => (int) $item['category_id'],
                'quantity' => (int) $line['quantity'],
                'unit_paisa' => (int) $line['unit_paisa'],
                'line_total_paisa' => (int) $line['line_total_paisa'],
            ];
            $stockLines[] = [
                'menu_item_id' => (int) $item['id'],
                'quantity' => (int) $line['quantity'],
                'option_ids' => CartService::optionIdsOf($line),
            ];
        }
        return [$lines, $pricingLines, $stockLines];
    }

    /** Inserts order lines (and their options) for an order, after $startIndex existing lines. */
    public static function insertLines(int $orderId, array $lines, int $startIndex = 0): void
    {
        foreach ($lines as $index => $line) {
            $item = $line['item'] ?? null;
            $unit = isset($line['unit_price_paisa'])
                ? (int) $line['unit_price_paisa'] - (int) $line['options_paisa']
                : (int) $item['price_paisa'];
            $orderItemId = Database::insert('order_items', [
                'order_id' => $orderId,
                'menu_item_id' => $item === null ? null : (int) $item['id'],
                'combo_id' => $line['combo_id'] ?? null,
                'combo_snapshot' => isset($line['combo_snapshot'])
                    ? json_encode($line['combo_snapshot'], JSON_UNESCAPED_UNICODE) : null,
                'name' => $line['name'] ?? $item['name'],
                'unit_price_paisa' => $unit,
                'quantity' => (int) $line['quantity'],
                'options_paisa' => (int) $line['options_paisa'],
                'line_total_paisa' => ($unit + (int) $line['options_paisa']) * (int) $line['quantity'],
                'note' => $line['note'],
                'fulfilment_source' => $line['fulfilment_source'] ?? $item['fulfilment_source'],
                'is_counter_shelf' => (bool) ($item['is_counter_shelf'] ?? false),
                'status' => 'pending',
                'sort_order' => $startIndex + $index,
            ]);
            foreach ($line['options'] as $option) {
                Database::insert('order_item_options', [
                    'order_item_id' => $orderItemId,
                    'group_name' => $option['group_name'],
                    'option_name' => $option['option_name'],
                    'price_add_on_paisa' => (int) $option['price_add_on_paisa'],
                ]);
            }
        }
    }

    /** Daily number such as A-042, restarting each cafe day (BR-13). */
    private static function nextNumber(): string
    {
        $date = Clock::today();
        Database::insertIgnore('order_counters', ['order_date' => $date, 'last_number' => 0]);
        $row = Database::fetch('SELECT last_number FROM order_counters WHERE order_date = ? FOR UPDATE', [$date]);
        $next = (int) $row['last_number'] + 1;
        Database::update('order_counters', ['last_number' => $next], ['order_date' => $date]);
        $prefix = trim((string) Settings::get('order_number_prefix')) ?: 'A';
        return $prefix . '-' . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    private static function activeTable(?string $number): ?array
    {
        if ($number === null || trim($number) === '') {
            return null;
        }
        return Database::fetch('SELECT * FROM cafe_tables WHERE number = ? AND is_active = TRUE', [trim($number)]);
    }

    // ---------- Lifecycle ----------

    /**
     * Moves an order to a new status after checking the lifecycle (P1-ORD-05).
     * $actor defaults to the signed-in user; pass ['id'=>null,'name'=>'System','role'=>'system']
     * for background jobs.
     */
    public static function transition(array $order, string $to, ?array $actor = null, ?string $reason = null): array
    {
        $from = (string) $order['status'];
        if ($from === $to) {
            return $order;
        }
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new DomainException(
                'Order ' . $order['number'] . ' is ' . status_label($from) . ' and cannot become ' . status_label($to) . '.'
            );
        }
        $fields = ['status' => $to, 'updated_at' => now_utc()];
        if ($to === 'confirmed') {
            $fields['confirmed_at'] = now_utc();
            $fields['expires_at'] = null;
        } elseif ($to === 'scheduled') {
            $fields['expires_at'] = null;
        } elseif ($to === 'ready') {
            $fields['ready_at'] = now_utc();
        } elseif ($to === 'completed') {
            $fields['completed_at'] = now_utc();
            $fields['completed_by_user_id'] = $actor['id'] ?? Auth::id();
        } elseif (in_array($to, ['cancelled', 'refunded'], true)) {
            $fields['cancelled_at'] = now_utc();
            $fields['cancelled_by_user_id'] = $actor['id'] ?? Auth::id();
            $fields['cancel_reason'] = $reason;
        }
        // Guarded update: only the row still in the old status moves, so two
        // screens acting at once cannot both win the same transition.
        $changed = Database::update(
            'orders',
            $fields,
            ['id' => (int) $order['id'], 'status' => $from]
        );
        if ($changed === 0) {
            throw new DomainException('Order ' . $order['number'] . ' just changed on another screen. Refresh and try again.');
        }
        $order = self::byId((int) $order['id']);
        self::recordHistory($order, $from, $to, $reason, $actor);
        Events::orderChanged($order);
        return $order;
    }

    /**
     * Payment succeeded: confirm the order (P1-PAY-03). A paid pre-order waits
     * as Scheduled until its queue entry time (P2-PRE-03); stock is deducted
     * and the receipt generated at confirmation (P2-STK-05, P2-RCP-01).
     * Inventory/shelf items are Ready at once.
     */
    public static function markConfirmed(int $orderId, ?array $actor = null): array
    {
        $order = self::byId($orderId);
        if (in_array($order['status'], ['scheduled', 'confirmed', 'preparing', 'ready', 'completed'], true)) {
            return $order; // already confirmed: exactly-once (BR-14)
        }
        if ((int) ($order['is_preorder'] ?? 0) === 1
            && !empty($order['queue_entry_at']) && $order['queue_entry_at'] > now_utc()) {
            $order = self::transition($order, 'scheduled', $actor, 'Pre-order paid; waiting for queue entry');
            Events::orderChanged($order);
            return $order;
        }
        return self::confirmNow($order, $actor);
    }

    private static function confirmNow(array $order, ?array $actor = null): array
    {
        $order = self::transition($order, 'confirmed', $actor);
        StockService::deductForOrder($order, $actor);
        ReceiptService::generate($order);
        $now = now_utc();
        Database::run(
            "UPDATE order_items SET status = 'ready', ready_at = ?, ready_by_user_id = ?
             WHERE order_id = ? AND fulfilment_source = 'inventory' AND status = 'pending'",
            [$now, $actor['id'] ?? Auth::id(), (int) $order['id']]
        );
        return self::refreshKitchenStatus((int) $order['id'], $actor);
    }

    /** Pre-orders enter the kitchen queue at pickup minus the setting (P2-PRE-03). */
    public static function releaseDuePreorders(): int
    {
        $rows = Database::fetchAll(
            "SELECT * FROM orders WHERE status = 'scheduled' AND queue_entry_at IS NOT NULL
             AND queue_entry_at <= ? ORDER BY queue_entry_at LIMIT 100",
            [now_utc()]
        );
        $system = ['id' => null, 'name' => 'System', 'role' => 'system'];
        $count = 0;
        foreach ($rows as $order) {
            try {
                Database::transaction(function () use ($order, $system): void {
                    $fresh = self::byId((int) $order['id']);
                    if ($fresh['status'] === 'scheduled') {
                        self::confirmNow($fresh, $system);
                    }
                });
                $count++;
            } catch (\Throwable) {
                // Another run released it first.
            }
        }
        return $count;
    }

    /**
     * Customer cancellation (P1-ORD-12, P2-PRE-06, P3-CAN-09): unpaid orders
     * cancel with no refund; Scheduled and Confirmed orders refund in full
     * (wallet by default) and become Refunded.
     */
    public static function cancelByCustomer(array $customer, string $publicId, ?string $reason = null, string $refundMethod = 'wallet'): array
    {
        $order = self::byPublicId($publicId);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $customer['id']) {
            throw new DomainException('That order does not exist.');
        }
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : 'Cancelled by customer';
        if (in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
            return self::cancel($order, $reason, $customer);
        }
        if ($order['status'] === 'scheduled') {
            if (!empty($order['queue_entry_at']) && $order['queue_entry_at'] <= now_utc()) {
                throw new DomainException('This pre-order has entered the kitchen queue and can no longer be cancelled here. Please ask at the counter.');
            }
            return self::cancelPaid($order, $reason, $customer, $refundMethod);
        }
        if ($order['status'] === 'confirmed') {
            return self::cancelPaid($order, $reason, $customer, $refundMethod);
        }
        throw new DomainException('This order can no longer be cancelled here because it is ' . status_label($order['status']) . '. Please ask at the counter.');
    }

    /** Admin cancel (ADO-07, P3-CAN): paid orders are refunded and become Refunded. */
    public static function cancelByAdmin(string $publicId, string $reason, ?array $admin = null, string $refundMethod = 'wallet'): array
    {
        $order = self::byPublicId($publicId);
        if ($order === null) {
            throw new DomainException('That order does not exist.');
        }
        if (trim($reason) === '') {
            throw new DomainException('Give a reason for cancelling this order.');
        }
        if (in_array($order['status'], ['completed', 'cancelled', 'refunded'], true)) {
            throw new DomainException('Order ' . $order['number'] . ' is already ' . status_label($order['status']) . '.');
        }
        $admin ??= Auth::user() ?? ['id' => null, 'full_name' => 'Admin', 'role' => 'admin'];
        $paid = PaymentService::paidPayment((int) $order['id']);
        if ($paid === null) {
            $order = self::cancel($order, trim($reason), $admin);
        } else {
            $method = $refundMethod;
            if ($method === 'wallet' && empty($order['customer_user_id'])) {
                $method = 'original';
            }
            $order = self::cancelPaid($order, trim($reason), $admin, $method);
        }
        AuditLog::record('order_cancelled_by_admin', 'order', (int) $order['id'], null, [
            'number' => $order['number'], 'reason' => trim($reason),
            'was_paid' => $paid !== null, 'payment_method' => $order['payment_method'],
        ]);
        return $order;
    }

    /**
     * Override cancellation for a Preparing order (P3-CAN-02): Order Taker or
     * Admin, with a reason and the PIN (taker). Full refund; prepared stock
     * is logged as wastage.
     */
    public static function overrideCancel(array $actor, string $publicId, string $reason, ?string $pin = null, string $refundMethod = 'wallet'): array
    {
        if (trim($reason) === '') {
            throw new DomainException('Give a reason for the override cancellation.');
        }
        $order = self::byPublicId($publicId)
            ?? throw new DomainException('That order does not exist.');
        if (!in_array($order['status'], ['preparing', 'ready'], true)) {
            throw new DomainException('Override cancellation is for Preparing orders. Order ' . $order['number'] . ' is ' . status_label($order['status']) . '.');
        }
        if (($actor['role'] ?? '') === 'order_taker') {
            PinService::verify($actor, $pin);
        }
        $method = $refundMethod;
        if ($method === 'wallet' && empty($order['customer_user_id'])) {
            $method = 'original';
        }
        $order = self::cancelPaid($order, trim($reason), $actor, $method, $pin);
        AuditLog::record('order_override_cancelled', 'order', (int) $order['id'], null, [
            'number' => $order['number'], 'reason' => trim($reason),
        ]);
        return $order;
    }

    /** Paid cancellation: refund in full, settle stock, status Refunded. */
    private static function cancelPaid(array $order, string $reason, array $actor, string $refundMethod, ?string $pin = null): array
    {
        $statusBefore = (string) $order['status'];
        $paid = PaymentService::paidPayment((int) $order['id']);
        if ($paid === null) {
            return self::cancel($order, $reason, $actor);
        }
        $remaining = (int) $paid['amount_paisa'] - RefundService::totalRefunded((int) $order['id']);
        if ($remaining > 0) {
            $refund = RefundService::issue($order, $remaining, $refundMethod, $reason, $actor, $pin);
            if ($refund['status'] === 'pending_approval') {
                throw new DomainException(
                    'The refund of ' . money($remaining) . ' for order ' . $order['number']
                    . ' is above the approval threshold and is waiting for a second Admin. '
                    . 'The order is unchanged until it is approved.'
                );
            }
        }
        return Database::transaction(function () use ($order, $reason, $actor, $statusBefore): array {
            $fresh = self::byId((int) $order['id']);
            StockService::settleCancelledOrder($fresh, $statusBefore, $actor);
            $fresh = self::transition($fresh, 'refunded', $actor, $reason);
            AuditLog::record('order_refunded_cancelled', 'order', (int) $fresh['id'], null, [
                'number' => $fresh['number'], 'reason' => $reason, 'status_before' => $statusBefore,
            ]);
            return $fresh;
        });
    }

    private static function cancel(array $order, string $reason, ?array $actor = null): array
    {
        return Database::transaction(function () use ($order, $reason, $actor): array {
            PaymentService::failPendingAttempts((int) $order['id'], 'Order cancelled: ' . $reason);
            $order = self::transition($order, 'cancelled', $actor, $reason);
            AuditLog::record('order_cancelled', 'order', (int) $order['id'], null, [
                'number' => $order['number'], 'reason' => $reason,
            ]);
            return $order;
        });
    }

    /** Only a Ready order can be marked Completed (P1-ORD-10). */
    public static function complete(int $orderId, ?array $actor = null): array
    {
        $order = self::byId($orderId);
        if ($order['status'] !== 'ready') {
            throw new DomainException('Only a Ready order can be completed. Order ' . $order['number'] . ' is ' . status_label($order['status']) . '.');
        }
        $order = Database::transaction(function () use ($order, $actor): array {
            $order = self::transition($order, 'completed', $actor);
            // A call alert for this order ends with it (plan assumption 9).
            Database::run(
                'UPDATE order_call_alerts SET acknowledged_at = ? WHERE order_id = ? AND acknowledged_at IS NULL',
                [now_utc(), (int) $order['id']]
            );
            AuditLog::record('order_completed', 'order', (int) $order['id'], null, ['number' => $order['number']]);
            LoyaltyService::earnForOrder($order);
            return $order;
        });
        return $order;
    }

    /** Unpaid orders past their expiry time are cancelled with reason "expired" (P1-ORD-11). */
    public static function expireUnpaid(): int
    {
        $rows = Database::fetchAll(
            "SELECT * FROM orders WHERE status IN ('placed', 'awaiting_payment')
             AND expires_at IS NOT NULL AND expires_at < ?
             AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.order_id = orders.id AND p.status = 'submitted')
             ORDER BY id LIMIT 100",
            [now_utc()]
        );
        $system = ['id' => null, 'name' => 'System', 'role' => 'system'];
        $count = 0;
        foreach ($rows as $order) {
            try {
                self::cancel($order, 'expired', $system);
                $count++;
            } catch (\Throwable) {
                // Another screen changed it first; the next run will see the new state.
            }
        }
        return $count;
    }

    // ---------- Kitchen (P1-KDS-05/06) ----------

    /**
     * One item moves Pending -> Preparing -> Ready (Pending -> Ready is allowed for
     * quick items). The first Preparing sets the order Preparing; when every item is
     * Ready the order becomes Ready.
     */
    public static function setItemStatus(int $orderItemId, string $to, array $actor): array
    {
        if (!in_array($to, ['preparing', 'ready'], true)) {
            throw new DomainException('An item can only move to Preparing or Ready.');
        }
        return Database::transaction(function () use ($orderItemId, $to, $actor): array {
            $item = Database::fetch(
                'SELECT oi.*, o.status AS order_status, o.number FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.id = ?',
                [$orderItemId]
            );
            if ($item === null) {
                throw new DomainException('That order item does not exist.');
            }
            if (!in_array($item['order_status'], ['confirmed', 'preparing'], true)) {
                throw new DomainException('Order ' . $item['number'] . ' is ' . status_label($item['order_status']) . ', so its items cannot change.');
            }
            $from = (string) $item['status'];
            // SRS: Pending -> Preparing -> Ready, no skipping or reversing (P1-ORD-05).
            $allowed = ['pending' => ['preparing'], 'preparing' => ['ready'], 'ready' => []];
            if (!in_array($to, $allowed[$from] ?? [], true)) {
                throw new DomainException($item['name'] . ' is already ' . status_label($from) . '.');
            }
            $fields = ['status' => $to];
            if ($to === 'preparing') {
                $fields['started_at'] = now_utc();
                $fields['started_by_user_id'] = (int) $actor['id'];
            } else {
                $fields['ready_at'] = now_utc();
                $fields['ready_by_user_id'] = (int) $actor['id'];
                if ($item['started_at'] === null) {
                    $fields['started_at'] = now_utc();
                    $fields['started_by_user_id'] = (int) $actor['id'];
                }
            }
            Database::update('order_items', $fields, ['id' => $orderItemId]);
            $order = self::byId((int) $item['order_id']);
            self::recordHistory($order, $from, $to, $item['name'], $actor, $orderItemId);
            AuditLog::record('order_item_status_changed', 'order_item', $orderItemId,
                ['status' => $from], ['status' => $to, 'order_number' => $item['number'], 'item' => $item['name']]);
            return self::refreshKitchenStatus((int) $item['order_id'], $actor);
        });
    }

    /** Order status follows its items once payment is confirmed. */
    private static function refreshKitchenStatus(int $orderId, ?array $actor = null): array
    {
        $order = self::byId($orderId);
        if (!in_array($order['status'], ['confirmed', 'preparing'], true)) {
            return $order;
        }
        $counts = Database::fetch(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN status = 'ready' THEN 1 ELSE 0 END) AS ready,
                    SUM(CASE WHEN status IN ('preparing', 'ready') THEN 1 ELSE 0 END) AS started
             FROM order_items WHERE order_id = ?",
            [$orderId]
        );
        if ((int) $counts['total'] > 0 && (int) $counts['ready'] === (int) $counts['total']) {
            $order = self::transition($order, 'ready', $actor);
            NotificationService::orderReady($order);
            return $order;
        }
        if ($order['status'] === 'confirmed' && (int) $counts['started'] > 0) {
            // Inventory items are Ready at confirmation; only kitchen work in
            // progress should move the order to Preparing.
            $kitchenStarted = (int) Database::value(
                "SELECT COUNT(*) FROM order_items WHERE order_id = ? AND fulfilment_source = 'kitchen' AND status IN ('preparing', 'ready')",
                [$orderId]
            );
            if ($kitchenStarted > 0) {
                return self::transition($order, 'preparing', $actor);
            }
        }
        Events::orderChanged($order);
        return $order;
    }

    // ---------- Staff notes and call alerts (COM-01, COM-03) ----------

    public static function addNote(int $orderId, array $author, string $note): array
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) {
            throw new DomainException('Write a note of up to 500 characters.');
        }
        $order = self::byId($orderId);
        $id = Database::insert('order_notes', [
            'order_id' => $orderId,
            'author_user_id' => (int) $author['id'],
            'author_name' => $author['full_name'],
            'author_role' => $author['role'],
            'note' => $note,
            'created_at' => now_utc(),
        ]);
        AuditLog::record('order_note_added', 'order', $orderId, null, ['number' => $order['number'], 'note' => $note]);
        Events::push('order.note', ['order_id' => $orderId, 'number' => $order['number']], 'staff');
        return Database::fetch('SELECT * FROM order_notes WHERE id = ?', [$id]);
    }

    /** "Call" alert asking the kitchen for one order (COM-03). */
    public static function callKitchen(int $orderId, array $requester, string $reason = 'Please prioritise this order'): array
    {
        $order = self::byId($orderId);
        if (in_array($order['status'], ['completed', 'cancelled'], true)) {
            throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status']) . '; there is nothing to call for.');
        }
        $existing = Database::fetch(
            'SELECT * FROM order_call_alerts WHERE order_id = ? AND acknowledged_at IS NULL ORDER BY id DESC LIMIT 1',
            [$orderId]
        );
        if ($existing !== null) {
            return $existing;
        }
        $id = Database::insert('order_call_alerts', [
            'order_id' => $orderId,
            'requested_by_user_id' => (int) $requester['id'],
            'requested_by_name' => $requester['full_name'],
            'reason' => mb_substr(trim($reason) ?: 'Please prioritise this order', 0, 100),
            'created_at' => now_utc(),
        ]);
        AuditLog::record('kitchen_called', 'order', $orderId, null, ['number' => $order['number'], 'reason' => $reason]);
        Events::push('kitchen.call', ['order_id' => $orderId, 'number' => $order['number']], 'kitchen_staff');
        Events::push('kitchen.call', ['order_id' => $orderId, 'number' => $order['number']], 'admin');
        return Database::fetch('SELECT * FROM order_call_alerts WHERE id = ?', [$id]);
    }

    public static function acknowledgeCall(int $orderId, array $actor): void
    {
        Database::run(
            'UPDATE order_call_alerts SET acknowledged_at = ?, acknowledged_by_user_id = ?
             WHERE order_id = ? AND acknowledged_at IS NULL',
            [now_utc(), (int) $actor['id'], $orderId]
        );
        AuditLog::record('kitchen_call_acknowledged', 'order', $orderId);
        Events::push('kitchen.call.acknowledged', ['order_id' => $orderId], 'staff');
    }

    // ---------- Queries ----------

    public static function byId(int $id): array
    {
        $order = Database::fetch('SELECT * FROM orders WHERE id = ?', [$id]);
        if ($order === null) {
            throw new DomainException('That order does not exist.');
        }
        return $order;
    }

    public static function byPublicId(string $publicId): ?array
    {
        return Database::fetch('SELECT * FROM orders WHERE public_id = ?', [$publicId]);
    }

    /** Full detail: order, snapshot items with options, payments, timeline, notes. */
    public static function detail(array $order): array
    {
        $items = Database::fetchAll('SELECT * FROM order_items WHERE order_id = ? ORDER BY sort_order, id', [(int) $order['id']]);
        foreach ($items as &$item) {
            $item['options'] = Database::fetchAll(
                'SELECT * FROM order_item_options WHERE order_item_id = ? ORDER BY id',
                [(int) $item['id']]
            );
        }
        unset($item);
        return [
            'order' => $order,
            'items' => $items,
            'payments' => PaymentService::forOrder((int) $order['id']),
            'history' => Database::fetchAll(
                'SELECT * FROM order_status_history WHERE order_id = ? ORDER BY id',
                [(int) $order['id']]
            ),
            'notes' => Database::fetchAll(
                'SELECT * FROM order_notes WHERE order_id = ? ORDER BY id',
                [(int) $order['id']]
            ),
            'refunds' => RefundService::forOrder((int) $order['id']),
            'receipt' => ReceiptService::forOrder($order),
            'feedback' => FeedbackService::forOrder((int) $order['id']),
            'call_alert' => Database::fetch(
                'SELECT * FROM order_call_alerts WHERE order_id = ? AND acknowledged_at IS NULL ORDER BY id DESC LIMIT 1',
                [(int) $order['id']]
            ),
        ];
    }

    /** Customer order history, newest first (P1-ORD-08). */
    public static function customerOrders(int $userId, int $limit = 50): array
    {
        $orders = Database::fetchAll(
            'SELECT * FROM orders WHERE customer_user_id = ? ORDER BY placed_at DESC, id DESC LIMIT ' . (int) $limit,
            [$userId]
        );
        return self::withItemSummary($orders);
    }

    /** Order Taker queue: Awaiting payment and Ready, oldest first (P1-ORD-09). */
    public static function counterQueue(): array
    {
        $orders = Database::fetchAll(
            "SELECT o.*, u.full_name AS customer_account_name FROM orders o
             LEFT JOIN users u ON u.id = o.customer_user_id
             WHERE o.status IN ('placed', 'awaiting_payment', 'scheduled', 'ready')
             ORDER BY o.placed_at, o.id"
        );
        return self::withItemSummary($orders);
    }

    /** Kitchen board: Confirmed and in-progress orders, oldest first (P1-KDS-01). */
    public static function kitchenBoard(): array
    {
        $redMinutes = Settings::int('red_after_minutes');
        $ageMinutes = Database::driver() === 'pgsql'
            ? "EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - COALESCE(confirmed_at, placed_at))) / 60"
            : "TIMESTAMPDIFF(MINUTE, COALESCE(confirmed_at, placed_at), UTC_TIMESTAMP())";
        $orders = Database::fetchAll(
            "SELECT * FROM orders WHERE status IN ('confirmed', 'preparing')
             ORDER BY is_rush DESC, is_preorder DESC,
                      ($ageMinutes >= ?) DESC,
                      COALESCE(group_id, id), placed_at, id",
            [$redMinutes]
        );
        $board = [];
        foreach ($orders as $order) {
            $detail = self::detail($order);
            $detail['age_minutes'] = Clock::minutesSince((string) ($order['confirmed_at'] ?? $order['placed_at']));
            $detail['band'] = self::waitBand($detail['age_minutes']);
            $board[] = $detail;
        }
        return $board;
    }

    /** Green, amber or red by waiting time, with the label shown as text too (P1-KDS-04). */
    public static function waitBand(int $ageMinutes): array
    {
        if ($ageMinutes >= Settings::int('red_after_minutes')) {
            return ['band' => 'red', 'label' => 'Waiting ' . $ageMinutes . ' min — urgent'];
        }
        if ($ageMinutes >= Settings::int('amber_after_minutes')) {
            return ['band' => 'amber', 'label' => 'Waiting ' . $ageMinutes . ' min'];
        }
        return ['band' => 'green', 'label' => 'Waiting ' . $ageMinutes . ' min'];
    }

    /**
     * Admin live orders with filters (ADO-01/02): status, channel, payment method,
     * payment status, table, date, staff (creator), customer and free text.
     */
    public static function adminList(array $filters = [], int $limit = 100): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (!empty($filters['status']) && in_array($filters['status'], self::STATUSES, true)) {
            $where[] = 'o.status = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['channel'])) {
            $where[] = 'o.channel = ?';
            $params[] = $filters['channel'];
        }
        if (!empty($filters['payment_method'])) {
            $where[] = 'o.payment_method = ?';
            $params[] = $filters['payment_method'];
        }
        if (!empty($filters['payment'])) {
            if ($filters['payment'] === 'paid') {
                $where[] = "EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND p.status = 'paid')";
            } elseif ($filters['payment'] === 'pending') {
                $where[] = "o.status IN ('placed', 'awaiting_payment')";
            } elseif ($filters['payment'] === 'failed') {
                $where[] = "EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND p.status = 'failed')
                             AND NOT EXISTS (SELECT 1 FROM payments p2 WHERE p2.order_id = o.id AND p2.status = 'paid')";
            }
        }
        if (!empty($filters['table'])) {
            $where[] = 'o.table_number = ?';
            $params[] = $filters['table'];
        }
        if (!empty($filters['date'])) {
            [$start, $end] = Clock::dayRange((string) $filters['date']);
            $where[] = 'o.placed_at >= ? AND o.placed_at < ?';
            array_push($params, $start, $end);
        }
        if (!empty($filters['staff'])) {
            $where[] = 'o.created_by_user_id = ?';
            $params[] = (int) $filters['staff'];
        }
        if (!empty($filters['customer'])) {
            $where[] = '(o.customer_name LIKE ? OR u.student_id LIKE ? OR u.full_name LIKE ?)';
            $like = '%' . $filters['customer'] . '%';
            array_push($params, $like, $like, $like);
        }
        if (!empty($filters['q'])) {
            $where[] = '(o.number LIKE ? OR o.customer_name LIKE ? OR o.table_number LIKE ? OR u.student_id LIKE ?)';
            $like = '%' . $filters['q'] . '%';
            array_push($params, $like, $like, $like, $like);
        }
        $orders = Database::fetchAll(
            'SELECT o.*, u.full_name AS customer_account_name, u.student_id,
                    creator.full_name AS created_by_name,
                    (SELECT p.status FROM payments p WHERE p.order_id = o.id ORDER BY p.id DESC LIMIT 1) AS latest_payment_status,
                    (SELECT p.method FROM payments p WHERE p.order_id = o.id AND p.status = \'paid\' LIMIT 1) AS paid_method
             FROM orders o
             LEFT JOIN users u ON u.id = o.customer_user_id
             LEFT JOIN users creator ON creator.id = o.created_by_user_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY o.placed_at DESC, o.id DESC LIMIT ' . (int) $limit,
            $params
        );
        return self::withItemSummary($orders);
    }

    /** Adds item_count and a one-line item summary to order rows. */
    public static function withItemSummary(array $orders): array
    {
        if ($orders === []) {
            return [];
        }
        $ids = array_map(fn (array $o) => (int) $o['id'], $orders);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $summary = [];
        $itemsSummary = Database::driver() === 'pgsql'
            ? "STRING_AGG(quantity::text || ' × ' || name, ', ' ORDER BY sort_order)"
            : "GROUP_CONCAT(CONCAT(quantity, ' × ', name) ORDER BY sort_order SEPARATOR ', ')";
        foreach (Database::fetchAll(
            "SELECT order_id, SUM(quantity) AS item_count,
                    $itemsSummary AS items_summary
             FROM order_items WHERE order_id IN ($marks) GROUP BY order_id",
            $ids
        ) as $row) {
            $summary[(int) $row['order_id']] = $row;
        }
        foreach ($orders as &$order) {
            $order['item_count'] = (int) ($summary[(int) $order['id']]['item_count'] ?? 0);
            $order['items_summary'] = $summary[(int) $order['id']]['items_summary'] ?? '';
        }
        unset($order);
        return $orders;
    }

    /** JSON-friendly order shape for the polling endpoints. */
    public static function present(array $order): array
    {
        return [
            'id' => (int) $order['id'],
            'public_id' => $order['public_id'],
            'number' => $order['number'],
            'status' => $order['status'],
            'status_label' => status_label($order['status']),
            'channel' => $order['channel'],
            'channel_label' => channel_label($order['channel']),
            'table_number' => $order['table_number'],
            'customer_name' => $order['customer_name'],
            'payment_method' => $order['payment_method'],
            'payment_method_label' => payment_method_label($order['payment_method']),
            'total_paisa' => (int) $order['total_paisa'],
            'total' => money($order['total_paisa']),
            'item_count' => (int) ($order['item_count'] ?? 0),
            'items_summary' => $order['items_summary'] ?? '',
            'is_rush' => (int) ($order['is_rush'] ?? 0) === 1,
            'is_preorder' => (int) ($order['is_preorder'] ?? 0) === 1,
            'scheduled_for' => !empty($order['scheduled_for']) ? Clock::format($order['scheduled_for']) : null,
            'stock_problem' => (int) ($order['stock_problem'] ?? 0) === 1,
            'group_id' => $order['group_id'] ?? null,
            'refunded_paisa' => (int) ($order['refunded_paisa'] ?? 0),
            'placed_at' => Clock::iso($order['placed_at']),
            'placed_label' => Clock::format($order['placed_at']),
            'age' => ago($order['placed_at']),
        ];
    }


    // ---------- Phase 2 order handling ----------

    /** Rush marking (P2-ORD-03), saved and audited. */
    public static function setRush(int $orderId, bool $rush, array $actor): array
    {
        $order = self::byId($orderId);
        if (in_array($order['status'], ['completed', 'cancelled', 'refunded'], true)) {
            throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status']) . ' and cannot be marked rush.');
        }
        Database::update('orders', ['is_rush' => $rush, 'updated_at' => now_utc()], ['id' => $orderId]);
        AuditLog::record($rush ? 'order_marked_rush' : 'order_rush_removed', 'order', $orderId, null,
            ['number' => $order['number']]);
        $order = self::byId($orderId);
        Events::orderChanged($order);
        return $order;
    }

    /** Move an order to another table, with a reason (P2-ORD-07). */
    public static function moveTable(int $orderId, string $tableNumber, string $reason, array $actor): array
    {
        if (trim($reason) === '') {
            throw new DomainException('Give a reason for moving the order.');
        }
        $order = self::byId($orderId);
        if (in_array($order['status'], ['completed', 'cancelled', 'refunded'], true)) {
            throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status']) . ' and cannot move tables.');
        }
        $table = self::activeTable($tableNumber)
            ?? throw new DomainException('Table ' . trim($tableNumber) . ' is not an active table.');
        Database::update('orders', [
            'table_id' => (int) $table['id'],
            'table_number' => $table['number'],
            'updated_at' => now_utc(),
        ], ['id' => $orderId]);
        AuditLog::record('order_moved_table', 'order', $orderId,
            ['table_number' => $order['table_number']],
            ['table_number' => $table['number'], 'reason' => trim($reason), 'number' => $order['number']]);
        $order = self::byId($orderId);
        Events::orderChanged($order);
        return $order;
    }

    /** Merge the active orders of two tables onto one table (P2-ORD-07). */
    public static function mergeTables(string $fromTable, string $toTable, string $reason, array $actor): int
    {
        if (trim($reason) === '') {
            throw new DomainException('Give a reason for merging the tables.');
        }
        $target = self::activeTable($toTable)
            ?? throw new DomainException('Table ' . trim($toTable) . ' is not an active table.');
        self::activeTable($fromTable)
            ?? throw new DomainException('Table ' . trim($fromTable) . ' is not an active table.');
        $orders = Database::fetchAll(
            "SELECT * FROM orders WHERE table_number = ?
             AND status IN ('placed', 'awaiting_payment', 'scheduled', 'confirmed', 'preparing', 'ready')",
            [trim($fromTable)]
        );
        foreach ($orders as $order) {
            self::moveTable((int) $order['id'], $target['number'], 'Merged from table ' . trim($fromTable) . ': ' . trim($reason), $actor);
        }
        AuditLog::record('tables_merged', 'cafe_table', $target['number'], null, [
            'from' => trim($fromTable), 'to' => $target['number'],
            'orders_moved' => count($orders), 'reason' => trim($reason),
        ]);
        return count($orders);
    }

    /** Every table with its active orders and total (P2-ORD-06). */
    public static function tableBoard(): array
    {
        $tables = Database::fetchAll(
            'SELECT t.*, a.name AS area_name FROM cafe_tables t
             LEFT JOIN table_areas a ON a.id = t.area_id
             WHERE t.is_active = TRUE ORDER BY a.sort_order, a.name, t.number'
        );
        foreach ($tables as &$table) {
            $orders = Database::fetchAll(
                "SELECT * FROM orders WHERE table_id = ?
                 AND status IN ('placed', 'awaiting_payment', 'scheduled', 'confirmed', 'preparing', 'ready')
                 ORDER BY placed_at",
                [(int) $table['id']]
            );
            $table['orders'] = self::withItemSummary($orders);
            $table['active_total_paisa'] = array_sum(array_map(fn ($o) => (int) $o['total_paisa'], $orders));
            $table['occupied'] = $orders !== [];
        }
        unset($table);
        return $tables;
    }

    // ---------- Favourites and reorder (P2-ORD-04/05) ----------

    public static function toggleFavourite(array $customer, int $menuItemId): bool
    {
        $exists = Database::exists(
            'SELECT 1 FROM favourites WHERE user_id = ? AND menu_item_id = ?',
            [(int) $customer['id'], $menuItemId]
        );
        if ($exists) {
            Database::delete('favourites', ['user_id' => (int) $customer['id'], 'menu_item_id' => $menuItemId]);
            return false;
        }
        if (MenuService::itemForSale($menuItemId) === null) {
            throw new DomainException('That item is not on the menu.');
        }
        Database::insertNoId('favourites', [
            'user_id' => (int) $customer['id'],
            'menu_item_id' => $menuItemId,
            'created_at' => now_utc(),
        ]);
        return true;
    }

    public static function favouriteIds(int $userId): array
    {
        return array_map('intval', Database::column(
            'SELECT menu_item_id FROM favourites WHERE user_id = ?',
            [$userId]
        ));
    }

    public static function favourites(int $userId): array
    {
        $items = [];
        foreach (self::favouriteIds($userId) as $itemId) {
            $item = MenuService::itemForSale($itemId);
            if ($item !== null) {
                $item['is_favourite'] = true;
                $items[] = $item;
            }
        }
        return $items;
    }

    /**
     * One-tap reorder (P2-ORD-05): items and options go into the cart at
     * current prices; unavailable items are skipped and listed.
     * Returns [added_count, skipped_names].
     */
    public static function reorder(array $customer, string $publicId): array
    {
        $order = self::byPublicId($publicId);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $customer['id']) {
            throw new DomainException('That order does not exist.');
        }
        $added = 0;
        $skipped = [];
        foreach (self::detail($order)['items'] as $item) {
            if (!empty($item['combo_id'])) {
                try {
                    $choices = [];
                    CartService::addCombo(
                        (int) $customer['id'], (int) $item['combo_id'], $choices,
                        (int) $item['quantity'], $item['note'],
                        json_decode((string) $item['combo_snapshot'], true) ?: []
                    );
                    $added++;
                } catch (DomainException) {
                    $skipped[] = $item['name'];
                }
                continue;
            }
            if (empty($item['menu_item_id'])) {
                $skipped[] = $item['name'];
                continue;
            }
            $menuItem = MenuService::itemForSale((int) $item['menu_item_id']);
            if ($menuItem === null || MenuService::isSoldOut($menuItem)) {
                $skipped[] = $item['name'];
                continue;
            }
            $optionIds = [];
            foreach (Database::fetchAll(
                'SELECT o.id FROM order_item_options oio
                 JOIN menu_item_option_groups miog ON miog.item_id = ?
                 JOIN options o ON o.group_id = miog.group_id AND o.name = oio.option_name AND o.is_active = TRUE
                 JOIN option_groups g ON g.id = o.group_id AND g.name = oio.group_name
                 WHERE oio.order_item_id = ?',
                [(int) $item['menu_item_id'], (int) $item['id']]
            ) as $row) {
                $optionIds[] = (int) $row['id'];
            }
            try {
                CartService::add((int) $customer['id'], (int) $item['menu_item_id'], $optionIds, (int) $item['quantity'], $item['note']);
                $added++;
            } catch (DomainException) {
                $skipped[] = $item['name'];
            }
        }
        return [$added, $skipped];
    }

    // ---------- Group shares and offline orders ----------

    /** A paid group share becomes its own order, paid from the wallet. */
    public static function placeGroupShare(array $customer, array $group, array $lines): array
    {
        $pricingLines = [];
        $stockLines = [];
        foreach ($lines as $line) {
            $item = $line['item'];
            $pricingLines[] = [
                'menu_item_id' => (int) $item['id'], 'category_id' => (int) $item['category_id'],
                'quantity' => (int) $line['quantity'],
                'unit_paisa' => (int) $item['price_paisa'] + (int) $line['options_paisa'],
                'line_total_paisa' => ((int) $item['price_paisa'] + (int) $line['options_paisa']) * (int) $line['quantity'],
            ];
            $stockLines[] = [
                'menu_item_id' => (int) $item['id'], 'quantity' => (int) $line['quantity'],
                'option_ids' => array_map(fn ($o) => (int) $o['option_id'], $line['options']),
            ];
        }
        StockService::assertCovered($stockLines);
        $pricing = PricingService::quote($pricingLines, $customer);
        if (WalletService::balance((int) $customer['id']) < $pricing['total_paisa']) {
            $balance = WalletService::balance((int) $customer['id']);
            throw new DomainException(
                'Your wallet balance is ' . money($balance) . ' and your share is '
                . money($pricing['total_paisa']) . ' — you are short by '
                . money($pricing['total_paisa'] - $balance) . '. Top up your wallet first.'
            );
        }
        $table = !empty($group['table_number']) ? self::activeTable((string) $group['table_number']) : null;
        return Database::transaction(function () use ($customer, $group, $lines, $pricing, $table): array {
            [$order, $payment] = self::createOrder([
                'customer_user_id' => (int) $customer['id'],
                'customer_name' => $customer['full_name'],
                'channel' => 'app',
                'table' => $table,
                'created_by_user_id' => (int) $customer['id'],
                'payment_method' => 'wallet',
                'customer_note' => 'Group order ' . $group['join_code'],
                'pricing' => $pricing,
                'customer' => $customer,
                'group_id' => (int) $group['id'],
            ], $lines);
            $payment = WalletService::payOrder($order, $customer);
            return [self::byId((int) $order['id']), $payment];
        });
    }

    /**
     * An offline cash order synced from the counter device (P5-OFF). It keeps
     * the price it was sold at; stock shortage flags instead of dropping it.
     */
    public static function placeOfflineOrder(array $taker, array $payload): array
    {
        $clientId = trim((string) ($payload['client_order_id'] ?? ''));
        $existing = Database::fetch('SELECT * FROM orders WHERE offline_client_id = ?', [$clientId]);
        if ($existing !== null) {
            return $existing;
        }
        $inputLines = (array) ($payload['lines'] ?? []);
        if ($inputLines === []) {
            throw new DomainException('The offline order has no items.');
        }
        $customer = null;
        $studentId = trim((string) ($payload['student_id'] ?? ''));
        if ($studentId !== '') {
            $customer = Database::fetch(
                "SELECT * FROM users WHERE student_id = ? AND role = 'customer' AND is_active = TRUE",
                [$studentId]
            );
        }
        $table = null;
        if (!empty($payload['table_number'])) {
            $table = self::activeTable((string) $payload['table_number']);
        }
        $lines = [];
        $pricingLines = [];
        foreach ($inputLines as $input) {
            $itemId = (int) ($input['menu_item_id'] ?? 0);
            $item = Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$itemId]);
            if ($item === null) {
                throw new DomainException('An offline order item no longer exists (ID ' . $itemId . ').');
            }
            $quantity = max(1, min(CartService::MAX_QUANTITY, (int) ($input['quantity'] ?? 1)));
            $soldUnit = isset($input['unit_paisa']) && is_numeric($input['unit_paisa'])
                ? max(0, (int) $input['unit_paisa'])
                : (int) $item['price_paisa'];
            $optionIds = array_map('intval', (array) ($input['option_ids'] ?? []));
            $options = [];
            $optionsPaisa = 0;
            if ($optionIds !== []) {
                try {
                    $saleItem = MenuService::itemForSale($itemId, true);
                    if ($saleItem !== null) {
                        [$options, $optionsPaisa] = MenuService::resolveOptions($saleItem, $optionIds);
                    }
                } catch (DomainException) {
                    $options = [];
                    $optionsPaisa = 0;
                }
            }
            $lines[] = [
                'item' => $item,
                'quantity' => $quantity,
                'note' => trim((string) ($input['note'] ?? '')) ?: null,
                'options' => $options,
                'options_paisa' => $optionsPaisa,
                // Sold price is kept exactly (P5-OFF-06).
                'unit_price_paisa' => $soldUnit,
            ];
            $pricingLines[] = [
                'menu_item_id' => $itemId, 'category_id' => (int) $item['category_id'],
                'quantity' => $quantity, 'unit_paisa' => $soldUnit,
                'line_total_paisa' => $soldUnit * $quantity,
            ];
        }
        $subtotal = array_sum(array_map(fn ($l) => $l['line_total_paisa'], $pricingLines));
        $pricing = [
            'subtotal_paisa' => $subtotal, 'discount_paisa' => 0, 'tax_paisa' => 0,
            'total_paisa' => $subtotal, 'promo' => null, 'promo_discount_paisa' => 0,
            'loyalty_discount_paisa' => 0, 'loyalty_points_redeemed' => 0,
            'account_discount_paisa' => 0, 'happy_hour_discount_paisa' => 0,
            'tax_rate_bp' => 0, 'prices_include_tax' => false,
        ];
        $amountReceived = isset($payload['amount_received_paisa']) && is_numeric($payload['amount_received_paisa'])
            ? (int) $payload['amount_received_paisa'] : $subtotal;
        $shiftId = !empty($payload['shift_id']) ? (int) $payload['shift_id'] : null;
        if ($shiftId !== null) {
            $shift = Database::fetch('SELECT * FROM shifts WHERE id = ? AND user_id = ?', [$shiftId, (int) $taker['id']]);
            if ($shift === null) {
                $shiftId = null;
            }
        }
        return Database::transaction(function () use ($taker, $payload, $customer, $table, $lines, $pricing, $amountReceived, $shiftId, $clientId): array {
            [$order, $payment] = self::createOrder([
                'customer_user_id' => $customer === null ? null : (int) $customer['id'],
                'customer_name' => $customer['full_name'] ?? (trim((string) ($payload['customer_name'] ?? '')) ?: 'Walk-in customer'),
                'channel' => 'counter',
                'table' => $table,
                'created_by_user_id' => (int) $taker['id'],
                'payment_method' => 'cash',
                'customer_note' => trim((string) ($payload['note'] ?? '')) ?: null,
                'pricing' => $pricing,
                'customer' => $customer,
                'offline_client_id' => $clientId,
                'provisional_number' => trim((string) ($payload['provisional_number'] ?? '')) ?: null,
            ], $lines);
            if ($shiftId !== null) {
                Database::update('payments', ['shift_id' => $shiftId], ['id' => (int) $payment['id']]);
                $payment = PaymentService::byId((int) $payment['id']);
            }
            PaymentService::confirmPaid($payment, 'cash', $taker, 'Offline order synced', max($amountReceived, (int) $order['total_paisa']));
            return self::byId((int) $order['id']);
        });
    }

    private static function recordHistory(array $order, ?string $from, string $to, ?string $reason, ?array $actor = null, ?int $orderItemId = null): void
    {
        $user = Auth::user();
        Database::insert('order_status_history', [
            'order_id' => (int) $order['id'],
            'order_item_id' => $orderItemId,
            'from_status' => $from,
            'to_status' => $to,
            'actor_user_id' => $actor['id'] ?? ($user['id'] ?? null),
            'actor_name' => $actor['name'] ?? ($actor['full_name'] ?? ($user['full_name'] ?? null)),
            'actor_role' => $actor['role'] ?? ($user['role'] ?? null),
            'reason' => $reason,
            'created_at' => now_utc(),
        ]);
    }
}
