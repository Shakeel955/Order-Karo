<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;

/**
 * Stock and recipes (P2-STK-01 to 11, P4-EXPY, BR-03/BR-06).
 * Quantities are integer milli-units (1000 = 1 unit). On hand is always the
 * sum of the add-only stock_movements ledger; there is no editable balance.
 */
final class StockService
{
    public const UNITS = ['kg', 'litre', 'piece', 'gram', 'ml'];

    public static function toMilli(float|string $quantity): int
    {
        return (int) round(((float) $quantity) * 1000);
    }

    public static function formatQty(int $milli, string $unit = ''): string
    {
        $value = $milli / 1000;
        $text = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
        if ($text === '-0' || $text === '') {
            $text = '0';
        }
        return $unit === '' ? $text : $text . ' ' . $unit;
    }

    // ---------- Stock items ----------

    public static function items(bool $includeInactive = false): array
    {
        $rows = Database::fetchAll(
            'SELECT s.*, COALESCE((SELECT SUM(m.quantity_milli) FROM stock_movements m WHERE m.stock_item_id = s.id), 0) AS on_hand_milli
             FROM stock_items s ' . ($includeInactive ? '' : 'WHERE s.is_active = 1') . ' ORDER BY s.name'
        );
        foreach ($rows as &$row) {
            $row['on_hand_milli'] = (int) $row['on_hand_milli'];
            $row['is_low'] = $row['on_hand_milli'] <= (int) $row['low_threshold_milli'];
        }
        unset($row);
        return $rows;
    }

    public static function item(int $id): ?array
    {
        $row = Database::fetch('SELECT * FROM stock_items WHERE id = ?', [$id]);
        if ($row !== null) {
            $row['on_hand_milli'] = self::balance($id);
        }
        return $row;
    }

    public static function balance(int $stockItemId): int
    {
        return (int) Database::value(
            'SELECT COALESCE(SUM(quantity_milli), 0) FROM stock_movements WHERE stock_item_id = ?',
            [$stockItemId]
        );
    }

    public static function saveItem(array $input, ?int $id, array $actor): int
    {
        $name = trim((string) ($input['name'] ?? ''));
        $unit = (string) ($input['unit'] ?? '');
        if ($name === '' || mb_strlen($name) > 100) {
            throw new DomainException('Give the stock item a name.');
        }
        if (!in_array($unit, self::UNITS, true)) {
            throw new DomainException('Choose a unit (kg, litre or piece) for ' . $name . '.');
        }
        if (!isset($input['low_threshold']) || !is_numeric($input['low_threshold']) || (float) $input['low_threshold'] < 0) {
            throw new DomainException('Set a low-stock threshold for ' . $name . ' (P2-STK-01).');
        }
        $fields = [
            'name' => $name,
            'unit' => $unit,
            'low_threshold_milli' => self::toMilli($input['low_threshold']),
            'is_perishable' => !empty($input['is_perishable']) ? 1 : 0,
            'updated_at' => now_utc(),
        ];
        return Database::transaction(function () use ($fields, $id, $actor, $input): int {
            $old = $id === null ? null : self::item($id);
            if ($id === null) {
                $id = Database::insert('stock_items', $fields + [
                    'created_by' => (int) $actor['id'], 'created_at' => now_utc(),
                ]);
                $opening = isset($input['opening_quantity']) && is_numeric($input['opening_quantity'])
                    ? self::toMilli($input['opening_quantity']) : 0;
                if ($opening !== 0) {
                    self::move($id, 'receipt', $opening, $actor, 'Opening stock', null, 'opening:' . $id);
                }
            } else {
                if ($old === null) {
                    throw new DomainException('That stock item does not exist.');
                }
                Database::update('stock_items', $fields, ['id' => $id]);
            }
            AuditLog::record($old === null ? 'stock_item_created' : 'stock_item_updated', 'stock_item', $id, $old, $fields);
            self::refreshAutoSoldOut();
            return $id;
        });
    }

    public static function setItemActive(int $id, bool $active, array $actor): void
    {
        $item = self::item($id) ?? throw new DomainException('That stock item does not exist.');
        Database::update('stock_items', ['is_active' => $active ? 1 : 0, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'stock_item_restored' : 'stock_item_deactivated', 'stock_item', $id,
            ['is_active' => (int) $item['is_active']], ['is_active' => $active ? 1 : 0]);
    }

    public static function deleteItem(int $id, array $actor): void
    {
        $item = self::item($id) ?? throw new DomainException('That stock item does not exist.');
        $used = (int) Database::value('SELECT COUNT(*) FROM stock_movements WHERE stock_item_id = ?', [$id])
            + (int) Database::value('SELECT COUNT(*) FROM recipe_ingredients WHERE stock_item_id = ?', [$id]);
        if ($used > 0) {
            throw new DomainException($item['name'] . ' has history, so it can only be deactivated, not deleted.');
        }
        Database::delete('stock_items', ['id' => $id]);
        AuditLog::record('stock_item_deleted', 'stock_item', $id, $item, null);
    }

    // ---------- Ledger ----------

    /**
     * Writes one ledger movement and returns it. $dedupeKey makes retries safe:
     * the same key never writes twice (exactly-once stock movement).
     */
    public static function move(
        int $stockItemId,
        string $type,
        int $quantityMilli,
        ?array $actor,
        ?string $reason = null,
        ?int $orderId = null,
        ?string $dedupeKey = null,
        ?int $batchId = null
    ): array {
        if ($dedupeKey !== null) {
            $existing = Database::fetch('SELECT * FROM stock_movements WHERE dedupe_key = ?', [$dedupeKey]);
            if ($existing !== null) {
                return $existing;
            }
        }
        // Lock the stock item row so balance_after is exact under concurrency.
        Database::fetch('SELECT id FROM stock_items WHERE id = ? FOR UPDATE', [$stockItemId]);
        $balance = self::balance($stockItemId) + $quantityMilli;
        $id = Database::insert('stock_movements', [
            'stock_item_id' => $stockItemId,
            'batch_id' => $batchId,
            'type' => $type,
            'quantity_milli' => $quantityMilli,
            'balance_after_milli' => $balance,
            'order_id' => $orderId,
            'user_id' => $actor['id'] ?? null,
            'user_name' => $actor['full_name'] ?? ($actor['name'] ?? null),
            'reason' => $reason === null ? null : mb_substr($reason, 0, 200),
            'dedupe_key' => $dedupeKey,
            'created_at' => now_utc(),
        ]);
        if ($batchId !== null) {
            Database::run(
                'UPDATE stock_batches SET quantity_remaining_milli = quantity_remaining_milli + ? WHERE id = ?',
                [$quantityMilli, $batchId]
            );
        }
        self::checkLowStock($stockItemId, $balance);
        return Database::fetch('SELECT * FROM stock_movements WHERE id = ?', [$id]);
    }

    /** Admin manual adjustment with a required reason (P2-STK-11). */
    public static function adjust(int $stockItemId, float $quantity, string $reason, array $actor): array
    {
        if (trim($reason) === '') {
            throw new DomainException('Give a reason for the stock adjustment.');
        }
        $milli = self::toMilli($quantity);
        if ($milli === 0) {
            throw new DomainException('The adjustment quantity cannot be zero.');
        }
        return Database::transaction(function () use ($stockItemId, $milli, $reason, $actor): array {
            $item = self::item($stockItemId) ?? throw new DomainException('That stock item does not exist.');
            $movement = self::move($stockItemId, 'adjustment', $milli, $actor, trim($reason));
            AuditLog::record('stock_adjusted', 'stock_item', $stockItemId,
                ['on_hand_milli' => $item['on_hand_milli']],
                ['on_hand_milli' => $movement['balance_after_milli'], 'reason' => trim($reason)]);
            self::refreshAutoSoldOut();
            return $movement;
        });
    }

    public static function movements(?int $stockItemId = null, int $limit = 200): array
    {
        $sql = 'SELECT m.*, s.name AS stock_name, s.unit, o.number AS order_number
                FROM stock_movements m JOIN stock_items s ON s.id = m.stock_item_id
                LEFT JOIN orders o ON o.id = m.order_id ';
        $params = [];
        if ($stockItemId !== null) {
            $sql .= 'WHERE m.stock_item_id = ? ';
            $params[] = $stockItemId;
        }
        $sql .= 'ORDER BY m.id DESC LIMIT ' . (int) $limit;
        return Database::fetchAll($sql, $params);
    }

    /** One Admin notification per low-stock event, not repeated until restocked (P2-NOT-04). */
    private static function checkLowStock(int $stockItemId, int $balance): void
    {
        $item = Database::fetch('SELECT * FROM stock_items WHERE id = ?', [$stockItemId]);
        if ($item === null) {
            return;
        }
        if ($balance > (int) $item['low_threshold_milli']) {
            if ($item['low_notified_at'] !== null) {
                Database::update('stock_items', ['low_notified_at' => null], ['id' => $stockItemId]);
            }
            return;
        }
        if ($item['low_notified_at'] === null) {
            Database::update('stock_items', ['low_notified_at' => now_utc()], ['id' => $stockItemId]);
            NotificationService::notifyAdmin(
                'low_stock',
                'Low stock: ' . $item['name'],
                $item['name'] . ' is down to ' . self::formatQty($balance, $item['unit'])
                    . ' (threshold ' . self::formatQty((int) $item['low_threshold_milli'], $item['unit']) . ').',
                '/admin/stock',
                'low-stock:' . $stockItemId . ':' . now_utc()
            );
        }
    }

    /** Kitchen flags an item as running low (P2-STK-10, P2-NOT-04). */
    public static function flagRunningLow(int $stockItemId, array $actor): void
    {
        $item = self::item($stockItemId) ?? throw new DomainException('That stock item does not exist.');
        NotificationService::notifyAdmin(
            'running_low',
            'Kitchen flagged running low: ' . $item['name'],
            ($actor['full_name'] ?? 'Kitchen Staff') . ' flagged ' . $item['name'] . ' as running low. On hand: '
                . self::formatQty($item['on_hand_milli'], $item['unit']) . '.',
            '/admin/stock',
            'running-low:' . $stockItemId . ':' . gmdate('Y-m-d-H')
        );
        AuditLog::record('stock_flagged_low', 'stock_item', $stockItemId, null, ['name' => $item['name']]);
        Events::push('stock.flagged', ['stock_item_id' => $stockItemId], 'admin');
    }

    // ---------- Recipes ----------

    public static function recipeFor(int $menuItemId): array
    {
        return Database::fetchAll(
            'SELECT ri.*, s.name AS stock_name, s.unit FROM recipe_ingredients ri
             JOIN recipes r ON r.id = ri.recipe_id JOIN stock_items s ON s.id = ri.stock_item_id
             WHERE r.menu_item_id = ? ORDER BY s.name',
            [$menuItemId]
        );
    }

    /** $ingredients: [stock_item_id => quantity in units]. Zero or less is rejected (P2-STK-02). */
    public static function saveRecipe(int $menuItemId, array $ingredients, array $actor): void
    {
        $item = Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$menuItemId])
            ?? throw new DomainException('That menu item does not exist.');
        $clean = [];
        foreach ($ingredients as $stockId => $quantity) {
            if (!is_numeric($quantity) || (float) $quantity <= 0) {
                throw new DomainException('Every recipe quantity for ' . $item['name'] . ' must be more than zero.');
            }
            $stock = self::item((int) $stockId) ?? throw new DomainException('One recipe ingredient does not exist.');
            $clean[(int) $stockId] = self::toMilli($quantity);
        }
        Database::transaction(function () use ($menuItemId, $clean, $actor, $item): void {
            $recipe = Database::fetch('SELECT * FROM recipes WHERE menu_item_id = ?', [$menuItemId]);
            if ($recipe === null) {
                $recipeId = Database::insert('recipes', [
                    'menu_item_id' => $menuItemId, 'created_by' => (int) $actor['id'],
                    'created_at' => now_utc(), 'updated_at' => now_utc(),
                ]);
            } else {
                $recipeId = (int) $recipe['id'];
                Database::update('recipes', ['updated_at' => now_utc()], ['id' => $recipeId]);
                Database::delete('recipe_ingredients', ['recipe_id' => $recipeId]);
            }
            foreach ($clean as $stockId => $milli) {
                Database::insert('recipe_ingredients', [
                    'recipe_id' => $recipeId, 'stock_item_id' => $stockId, 'quantity_milli' => $milli,
                ]);
            }
            AuditLog::record('recipe_saved', 'menu_item', $menuItemId, null,
                ['item' => $item['name'], 'ingredients' => $clean]);
            self::refreshAutoSoldOut();
        });
    }

    public static function optionIngredients(int $optionId): array
    {
        return Database::fetchAll(
            'SELECT oi.*, s.name AS stock_name, s.unit FROM option_ingredients oi
             JOIN stock_items s ON s.id = oi.stock_item_id WHERE oi.option_id = ? ORDER BY s.name',
            [$optionId]
        );
    }

    public static function saveOptionIngredients(int $optionId, array $ingredients, array $actor): void
    {
        $option = Database::fetch('SELECT * FROM options WHERE id = ?', [$optionId])
            ?? throw new DomainException('That option does not exist.');
        $clean = [];
        foreach ($ingredients as $stockId => $quantity) {
            if (!is_numeric($quantity) || (float) $quantity <= 0) {
                throw new DomainException('Every option ingredient quantity must be more than zero.');
            }
            self::item((int) $stockId) ?? throw new DomainException('One ingredient does not exist.');
            $clean[(int) $stockId] = self::toMilli($quantity);
        }
        Database::transaction(function () use ($optionId, $clean, $option): void {
            Database::delete('option_ingredients', ['option_id' => $optionId]);
            foreach ($clean as $stockId => $milli) {
                Database::insert('option_ingredients', [
                    'option_id' => $optionId, 'stock_item_id' => $stockId, 'quantity_milli' => $milli,
                ]);
            }
            AuditLog::record('option_ingredients_saved', 'option', $optionId, null,
                ['option' => $option['name'], 'ingredients' => $clean]);
            self::refreshAutoSoldOut();
        });
    }

    // ---------- Requirements for order lines ----------

    /**
     * Stock needed for order lines. Each line: menu_item_id (nullable for combos),
     * quantity, option_ids (array), combo_snapshot (decoded array or null).
     * Returns [stock_item_id => milli needed].
     */
    public static function requirementsForLines(array $lines): array
    {
        $need = [];
        foreach ($lines as $line) {
            $quantity = max(1, (int) ($line['quantity'] ?? 1));
            if (!empty($line['combo_snapshot'])) {
                foreach ((array) $line['combo_snapshot'] as $component) {
                    $sub = self::requirementsForLines([[
                        'menu_item_id' => (int) $component['menu_item_id'],
                        'quantity' => (int) $component['quantity'] * $quantity,
                        'option_ids' => [],
                    ]]);
                    foreach ($sub as $stockId => $milli) {
                        $need[$stockId] = ($need[$stockId] ?? 0) + $milli;
                    }
                }
                continue;
            }
            $menuItemId = (int) ($line['menu_item_id'] ?? 0);
            if ($menuItemId <= 0) {
                continue;
            }
            $item = Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$menuItemId]);
            if ($item === null) {
                continue;
            }
            // Inventory-source items deduct their linked stock item, one unit each (P2-STK-04).
            if ($item['fulfilment_source'] === 'inventory' && !empty($item['stock_item_id'])) {
                $stockId = (int) $item['stock_item_id'];
                $need[$stockId] = ($need[$stockId] ?? 0) + 1000 * $quantity;
            }
            foreach (self::recipeFor($menuItemId) as $ingredient) {
                $stockId = (int) $ingredient['stock_item_id'];
                $need[$stockId] = ($need[$stockId] ?? 0) + (int) $ingredient['quantity_milli'] * $quantity;
            }
            foreach ((array) ($line['option_ids'] ?? []) as $optionId) {
                foreach (self::optionIngredients((int) $optionId) as $ingredient) {
                    $stockId = (int) $ingredient['stock_item_id'];
                    $need[$stockId] = ($need[$stockId] ?? 0) + (int) $ingredient['quantity_milli'] * $quantity;
                }
            }
        }
        return $need;
    }

    /** Lines of a stored order in requirements shape. */
    public static function orderLines(int $orderId): array
    {
        $lines = [];
        foreach (Database::fetchAll('SELECT * FROM order_items WHERE order_id = ? ORDER BY sort_order, id', [$orderId]) as $item) {
            $optionIds = [];
            // Option ingredients are matched by the snapshot names via live options of the item.
            foreach (Database::fetchAll(
                'SELECT o.id FROM order_item_options oio
                 JOIN menu_item_option_groups miog ON miog.item_id = ?
                 JOIN options o ON o.group_id = miog.group_id AND o.name = oio.option_name
                 JOIN option_groups g ON g.id = o.group_id AND g.name = oio.group_name
                 WHERE oio.order_item_id = ?',
                [(int) ($item['menu_item_id'] ?? 0), (int) $item['id']]
            ) as $row) {
                $optionIds[] = (int) $row['id'];
            }
            $lines[] = [
                'menu_item_id' => $item['menu_item_id'] === null ? null : (int) $item['menu_item_id'],
                'quantity' => (int) $item['quantity'],
                'option_ids' => $optionIds,
                'combo_snapshot' => $item['combo_snapshot'] ? json_decode((string) $item['combo_snapshot'], true) : null,
                'name' => $item['name'],
            ];
        }
        return $lines;
    }

    /**
     * Refuses when current stock cannot cover the lines (P2-STK-07).
     * Returns a list of shortfalls: [stock_item_id, name, needed_milli, on_hand_milli, unit].
     */
    public static function shortfalls(array $lines): array
    {
        $short = [];
        foreach (self::requirementsForLines($lines) as $stockId => $needed) {
            $onHand = self::balance($stockId);
            if ($onHand < $needed) {
                $item = self::item($stockId);
                $short[] = [
                    'stock_item_id' => $stockId,
                    'name' => $item['name'] ?? 'Stock item',
                    'unit' => $item['unit'] ?? '',
                    'needed_milli' => $needed,
                    'on_hand_milli' => $onHand,
                ];
            }
        }
        return $short;
    }

    public static function assertCovered(array $lines, string $context = 'order'): void
    {
        $short = self::shortfalls($lines);
        if ($short !== []) {
            $first = $short[0];
            throw new DomainException(
                'Not enough ' . $first['name'] . ' in stock for this ' . $context . ' (need '
                . self::formatQty($first['needed_milli'], $first['unit']) . ', have '
                . self::formatQty($first['on_hand_milli'], $first['unit']) . '). Please remove or reduce that item.'
            );
        }
    }

    // ---------- Deduction on confirmation (P2-STK-05/06) ----------

    /**
     * Deducts stock for a confirmed order exactly once, in the caller's
     * transaction. A paid order is never cancelled for lack of stock: a
     * shortfall is recorded and the order is flagged "Stock problem".
     */
    public static function deductForOrder(array $order, ?array $actor = null): bool
    {
        $orderId = (int) $order['id'];
        $fresh = Database::fetch('SELECT stock_deducted_at, number FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if ($fresh === null || $fresh['stock_deducted_at'] !== null) {
            return false;
        }
        $need = self::requirementsForLines(self::orderLines($orderId));
        $problem = false;
        foreach ($need as $stockId => $milli) {
            $onHand = self::balance($stockId);
            if ($onHand < $milli) {
                $problem = true;
            }
            self::deductWithBatches($stockId, $milli, $actor, $orderId, 'sale', 'Order ' . $fresh['number']);
        }
        Database::update('orders', [
            'stock_deducted_at' => now_utc(),
            'stock_problem' => $problem ? 1 : 0,
        ], ['id' => $orderId]);
        if ($problem) {
            NotificationService::notifyAdmin(
                'stock_problem',
                'Stock problem on order ' . $fresh['number'],
                'Order ' . $fresh['number'] . ' was paid and confirmed, but stock was short. '
                    . 'The shortfall is recorded in stock movements.',
                '/admin/stock',
                'stock-problem:' . $orderId,
                $orderId
            );
            AuditLog::record('order_stock_problem', 'order', $orderId, null, ['number' => $fresh['number']]);
        }
        self::refreshAutoSoldOut();
        return true;
    }

    /** FEFO: deduct from the earliest-expiring usable batch first (P4-EXPY-02). */
    private static function deductWithBatches(
        int $stockId,
        int $milli,
        ?array $actor,
        ?int $orderId,
        string $type,
        string $reason
    ): void {
        $remaining = $milli;
        $today = \App\Core\Clock::today();
        $batches = Database::fetchAll(
            'SELECT * FROM stock_batches WHERE stock_item_id = ? AND quantity_remaining_milli > 0
             AND written_off_at IS NULL AND (expiry_date IS NULL OR expiry_date >= ?)
             ORDER BY (expiry_date IS NULL), expiry_date, id FOR UPDATE',
            [$stockId, $today]
        );
        $index = 0;
        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (int) $batch['quantity_remaining_milli']);
            self::move($stockId, $type, -$take, $actor, $reason, $orderId,
                $orderId === null ? null : 'order:' . $orderId . ':stock:' . $stockId . ':batch:' . $batch['id'],
                (int) $batch['id']);
            $remaining -= $take;
            $index++;
        }
        if ($remaining > 0) {
            // No (or not enough) batch stock: the ledger still records the full
            // deduction so on hand always equals the sum of movements.
            self::move($stockId, $type, -$remaining, $actor, $reason, $orderId,
                $orderId === null ? null : 'order:' . $orderId . ':stock:' . $stockId . ':nobatch');
        }
    }

    /**
     * Cancellation stock handling (P3-CAN-07): before Preparing the stock is
     * returned; after Preparing, prepared items are wastage "cancelled order".
     */
    public static function settleCancelledOrder(array $order, string $statusBeforeCancel, ?array $actor = null): void
    {
        $orderId = (int) $order['id'];
        $fresh = Database::fetch('SELECT stock_deducted_at, stock_returned_at, number FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
        if ($fresh === null || $fresh['stock_deducted_at'] === null || $fresh['stock_returned_at'] !== null) {
            return;
        }
        $type = in_array($statusBeforeCancel, ['preparing', 'ready', 'completed'], true) ? 'wastage' : 'return';
        $reason = $type === 'wastage' ? 'cancelled order' : 'Order ' . $fresh['number'] . ' cancelled before preparing';
        foreach (self::requirementsForLines(self::orderLines($orderId)) as $stockId => $milli) {
            if ($type === 'return') {
                self::move($stockId, 'return', $milli, $actor, $reason, $orderId,
                    'order:' . $orderId . ':return:' . $stockId);
            } else {
                // Already deducted at confirmation; record the wastage of the
                // prepared quantity as a zero-net pair is wrong, so log a
                // wastage movement for the quantity and a matching return of
                // the sale deduction is NOT made: net stock stays deducted.
                // The wastage log entry carries the quantity for reporting.
                self::move($stockId, 'wastage', 0, $actor, $reason . ' (' . self::formatQty($milli) . ' prepared)',
                    $orderId, 'order:' . $orderId . ':wastage:' . $stockId);
            }
        }
        Database::update('orders', ['stock_returned_at' => now_utc()], ['id' => $orderId]);
        self::refreshAutoSoldOut();
    }

    /**
     * Automatic sold-out (P2-STK-09): an item sells out when any required
     * ingredient reaches zero. Separate from the manual flag; clears itself
     * when stock returns.
     */
    public static function refreshAutoSoldOut(): void
    {
        $items = Database::fetchAll('SELECT id, fulfilment_source, stock_item_id, auto_sold_out FROM menu_items WHERE is_active = 1');
        foreach ($items as $item) {
            $soldOut = false;
            if ($item['fulfilment_source'] === 'inventory' && !empty($item['stock_item_id'])) {
                $soldOut = self::balance((int) $item['stock_item_id']) <= 0;
            }
            if (!$soldOut) {
                foreach (self::recipeFor((int) $item['id']) as $ingredient) {
                    if (self::balance((int) $ingredient['stock_item_id']) < (int) $ingredient['quantity_milli']) {
                        $soldOut = true;
                        break;
                    }
                }
            }
            if ((int) $item['auto_sold_out'] !== ($soldOut ? 1 : 0)) {
                Database::update('menu_items', ['auto_sold_out' => $soldOut ? 1 : 0], ['id' => (int) $item['id']]);
                Events::push('menu.changed', ['menu_item_id' => (int) $item['id'], 'auto_sold_out' => $soldOut], 'all');
            }
        }
    }

    // ---------- Batches and expiry (P4-EXPY) ----------

    public static function batches(?int $stockItemId = null): array
    {
        $sql = 'SELECT b.*, s.name AS stock_name, s.unit, sup.name AS supplier_name
                FROM stock_batches b JOIN stock_items s ON s.id = b.stock_item_id
                LEFT JOIN suppliers sup ON sup.id = b.supplier_id ';
        $params = [];
        if ($stockItemId !== null) {
            $sql .= 'WHERE b.stock_item_id = ? ';
            $params[] = $stockItemId;
        }
        $sql .= 'ORDER BY (b.expiry_date IS NULL), b.expiry_date, b.id';
        return Database::fetchAll($sql, $params);
    }

    public static function receiveBatch(
        int $stockItemId,
        float $quantity,
        string $batchNumber,
        ?string $expiryDate,
        int $unitCostPaisa,
        ?int $supplierId,
        array $actor,
        ?string $dedupeKey = null
    ): array {
        $item = self::item($stockItemId) ?? throw new DomainException('That stock item does not exist.');
        $milli = self::toMilli($quantity);
        if ($milli <= 0) {
            throw new DomainException('Received quantity must be more than zero.');
        }
        if ((int) $item['is_perishable'] === 1 && (trim($batchNumber) === '' || $expiryDate === null || $expiryDate === '')) {
            throw new DomainException($item['name'] . ' is perishable, so it needs a batch number and an expiry date (P4-EXPY-01).');
        }
        return Database::transaction(function () use ($stockItemId, $milli, $batchNumber, $expiryDate, $unitCostPaisa, $supplierId, $actor, $dedupeKey, $item): array {
            $batchId = Database::insert('stock_batches', [
                'stock_item_id' => $stockItemId,
                'batch_number' => trim($batchNumber) ?: ('B-' . gmdate('YmdHis')),
                'expiry_date' => $expiryDate ?: null,
                'quantity_received_milli' => $milli,
                'quantity_remaining_milli' => 0,
                'unit_cost_paisa' => $unitCostPaisa,
                'supplier_id' => $supplierId,
                'received_at' => now_utc(),
                'created_at' => now_utc(),
            ]);
            self::move($stockItemId, 'receipt', $milli, $actor,
                'Received batch ' . (trim($batchNumber) ?: $batchId), null,
                $dedupeKey ?? ('batch-receipt:' . $batchId), $batchId);
            AuditLog::record('stock_received', 'stock_item', $stockItemId, null, [
                'name' => $item['name'], 'quantity_milli' => $milli,
                'batch_number' => $batchNumber, 'expiry_date' => $expiryDate,
                'unit_cost_paisa' => $unitCostPaisa,
            ]);
            self::refreshAutoSoldOut();
            return Database::fetch('SELECT * FROM stock_batches WHERE id = ?', [$batchId]);
        });
    }

    /** Alerts for batches expiring within the setting; one alert per batch (P4-EXPY-03). */
    public static function alertExpiringBatches(): int
    {
        $days = \App\Core\Settings::int('expiry_alert_days');
        $limit = gmdate('Y-m-d', strtotime(\App\Core\Clock::today() . ' +' . $days . ' days'));
        $rows = Database::fetchAll(
            'SELECT b.*, s.name AS stock_name, s.unit FROM stock_batches b
             JOIN stock_items s ON s.id = b.stock_item_id
             WHERE b.expiry_date IS NOT NULL AND b.expiry_date <= ? AND b.quantity_remaining_milli > 0
               AND b.written_off_at IS NULL AND b.expiry_alerted_at IS NULL',
            [$limit]
        );
        foreach ($rows as $batch) {
            $expired = $batch['expiry_date'] < \App\Core\Clock::today();
            NotificationService::notifyAdmin(
                'expiry',
                ($expired ? 'Expired batch: ' : 'Expiring soon: ') . $batch['stock_name'],
                'Batch ' . $batch['batch_number'] . ' of ' . $batch['stock_name'] . ' ('
                    . self::formatQty((int) $batch['quantity_remaining_milli'], $batch['unit'])
                    . ') ' . ($expired ? 'expired on ' : 'expires on ') . $batch['expiry_date'] . '.',
                '/admin/purchasing',
                'expiry-batch:' . $batch['id']
            );
            Events::push('stock.expiry', ['batch_id' => (int) $batch['id']], 'kitchen_staff');
            Database::update('stock_batches', ['expiry_alerted_at' => now_utc()], ['id' => (int) $batch['id']]);
        }
        return count($rows);
    }

    /** Admin confirms an expired batch write-off as wastage "expired" (P4-EXPY-04). */
    public static function writeOffExpiredBatch(int $batchId, array $actor): void
    {
        Database::transaction(function () use ($batchId, $actor): void {
            $batch = Database::fetch('SELECT * FROM stock_batches WHERE id = ? FOR UPDATE', [$batchId])
                ?? throw new DomainException('That batch does not exist.');
            if ($batch['written_off_at'] !== null) {
                throw new DomainException('That batch was already written off.');
            }
            $remaining = (int) $batch['quantity_remaining_milli'];
            if ($remaining > 0) {
                self::move((int) $batch['stock_item_id'], 'wastage', -$remaining, $actor,
                    'expired', null, 'batch-writeoff:' . $batchId, $batchId);
            }
            Database::update('stock_batches', ['written_off_at' => now_utc()], ['id' => $batchId]);
            AuditLog::record('batch_written_off', 'stock_batch', $batchId, null, [
                'batch_number' => $batch['batch_number'], 'quantity_milli' => $remaining, 'reason' => 'expired',
            ]);
            self::refreshAutoSoldOut();
        });
    }

    // ---------- CSV (ADM-04 stock items) ----------

    public static function exportCsv(): string
    {
        $rows = [['name', 'unit', 'on_hand', 'low_threshold', 'perishable']];
        foreach (self::items(true) as $item) {
            $rows[] = [
                $item['name'], $item['unit'],
                self::formatQty($item['on_hand_milli']),
                self::formatQty((int) $item['low_threshold_milli']),
                (int) $item['is_perishable'] === 1 ? 'yes' : 'no',
            ];
        }
        return self::csv($rows);
    }

    /** Imports stock items from CSV text. Returns [created, errors[]]. */
    public static function importCsv(string $csv, array $actor): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        if ($lines === []) {
            throw new DomainException('The CSV file is empty.');
        }
        $header = array_map(fn ($h) => strtolower(trim((string) $h)), str_getcsv(array_shift($lines)));
        $created = 0;
        $errors = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $values = str_getcsv($line);
            $row = [];
            foreach ($header as $i => $key) {
                $row[$key] = $values[$i] ?? '';
            }
            try {
                if (Database::exists('SELECT 1 FROM stock_items WHERE name = ?', [trim((string) ($row['name'] ?? ''))])) {
                    $errors[] = 'Row ' . ($index + 2) . ': ' . trim((string) $row['name']) . ' already exists, skipped.';
                    continue;
                }
                self::saveItem([
                    'name' => $row['name'] ?? '',
                    'unit' => $row['unit'] ?? '',
                    'low_threshold' => $row['low_threshold'] ?? '',
                    'is_perishable' => in_array(strtolower(trim((string) ($row['perishable'] ?? ''))), ['yes', '1', 'true'], true),
                    'opening_quantity' => $row['on_hand'] ?? 0,
                ], null, $actor);
                $created++;
            } catch (DomainException $e) {
                $errors[] = 'Row ' . ($index + 2) . ': ' . $e->getMessage();
            }
        }
        return [$created, $errors];
    }

    public static function csv(array $rows): string
    {
        $out = "\xEF\xBB\xBF";
        foreach ($rows as $row) {
            $cells = array_map(static function ($value): string {
                $value = (string) ($value ?? '');
                return preg_match('/[",\r\n]/', $value) ? '"' . str_replace('"', '""', $value) . '"' : $value;
            }, $row);
            $out .= implode(',', $cells) . "\r\n";
        }
        return $out;
    }
}
