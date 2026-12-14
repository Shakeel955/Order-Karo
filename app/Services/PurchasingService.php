<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;

/**
 * Suppliers and purchasing (P4-SUP-01 to 06) and wastage (P4-WST-01 to 03).
 */
final class PurchasingService
{
    // ---------- Suppliers ----------

    public static function suppliers(bool $includeInactive = false): array
    {
        $rows = Database::fetchAll(
            'SELECT * FROM suppliers ' . ($includeInactive ? '' : 'WHERE is_active = 1') . ' ORDER BY name'
        );
        foreach ($rows as &$row) {
            $row['items'] = Database::fetchAll(
                'SELECT s.id, s.name, s.unit FROM supplier_items si
                 JOIN stock_items s ON s.id = si.stock_item_id WHERE si.supplier_id = ? ORDER BY s.name',
                [(int) $row['id']]
            );
            $row['po_count'] = (int) Database::value(
                'SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = ?',
                [(int) $row['id']]
            );
        }
        unset($row);
        return $rows;
    }

    public static function saveSupplier(array $input, array $stockItemIds, ?int $id, array $actor): int
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw new DomainException('Give the supplier a name.');
        }
        return Database::transaction(function () use ($input, $stockItemIds, $id, $actor, $name): int {
            $fields = [
                'name' => $name,
                'contact' => trim((string) ($input['contact'] ?? '')) ?: null,
                'payment_terms' => trim((string) ($input['payment_terms'] ?? '')) ?: null,
                'is_active' => !isset($input['is_active']) || !empty($input['is_active']) ? 1 : 0,
                'updated_at' => now_utc(),
            ];
            if ($id === null) {
                $id = Database::insert('suppliers', $fields + [
                    'created_by' => (int) $actor['id'], 'created_at' => now_utc(),
                ]);
            } else {
                Database::update('suppliers', $fields, ['id' => $id]);
                Database::delete('supplier_items', ['supplier_id' => $id]);
            }
            foreach (array_unique(array_map('intval', $stockItemIds)) as $stockId) {
                if ($stockId > 0 && Database::exists('SELECT 1 FROM stock_items WHERE id = ?', [$stockId])) {
                    Database::run(
                        'INSERT IGNORE INTO supplier_items (supplier_id, stock_item_id) VALUES (?, ?)',
                        [$id, $stockId]
                    );
                }
            }
            AuditLog::record('supplier_saved', 'supplier', $id, null, ['name' => $name]);
            return $id;
        });
    }

    public static function setSupplierActive(int $id, bool $active, array $actor): void
    {
        Database::update('suppliers', ['is_active' => $active ? 1 : 0, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'supplier_restored' : 'supplier_deactivated', 'supplier', $id);
    }

    public static function deleteSupplier(int $id, array $actor): void
    {
        if (Database::exists('SELECT 1 FROM purchase_orders WHERE supplier_id = ?', [$id])) {
            throw new DomainException('That supplier has purchase orders, so it can only be deactivated, not deleted.');
        }
        $old = Database::fetch('SELECT * FROM suppliers WHERE id = ?', [$id]);
        Database::delete('suppliers', ['id' => $id]);
        AuditLog::record('supplier_deleted', 'supplier', $id, $old, null);
    }

    // ---------- Purchase orders ----------

    public static function purchaseOrders(?string $status = null): array
    {
        $where = '1 = 1';
        $params = [];
        if ($status !== null && $status !== '') {
            $where = 'po.status = ?';
            $params[] = $status;
        }
        return Database::fetchAll(
            "SELECT po.*, s.name AS supplier_name,
                    (SELECT COUNT(*) FROM purchase_order_items i WHERE i.purchase_order_id = po.id) AS line_count,
                    (SELECT COALESCE(SUM(i.quantity_milli * i.expected_unit_cost_paisa / 1000), 0)
                     FROM purchase_order_items i WHERE i.purchase_order_id = po.id) AS expected_total_paisa
             FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id
             WHERE $where ORDER BY po.created_at DESC, po.id DESC LIMIT 200",
            $params
        );
    }

    public static function purchaseOrder(int $id): ?array
    {
        $po = Database::fetch(
            'SELECT po.*, s.name AS supplier_name, s.contact AS supplier_contact, s.payment_terms
             FROM purchase_orders po JOIN suppliers s ON s.id = po.supplier_id WHERE po.id = ?',
            [$id]
        );
        if ($po === null) {
            return null;
        }
        $po['items'] = Database::fetchAll(
            'SELECT i.*, s.name AS stock_name, s.unit, s.is_perishable
             FROM purchase_order_items i JOIN stock_items s ON s.id = i.stock_item_id
             WHERE i.purchase_order_id = ? ORDER BY s.name',
            [$id]
        );
        $po['receipts'] = Database::fetchAll(
            'SELECT g.*, s.name AS stock_name, s.unit FROM goods_received g
             JOIN stock_items s ON s.id = g.stock_item_id
             JOIN purchase_order_items i ON i.id = g.purchase_order_item_id
             WHERE i.purchase_order_id = ? ORDER BY g.id',
            [$id]
        );
        return $po;
    }

    /** $lines: [['stock_item_id','quantity'(units),'expected_unit_cost_paisa'], ...] */
    public static function createPurchaseOrder(int $supplierId, array $lines, ?string $note, array $actor): array
    {
        if (!Database::exists('SELECT 1 FROM suppliers WHERE id = ? AND is_active = 1', [$supplierId])) {
            throw new DomainException('Choose an active supplier.');
        }
        $clean = self::cleanLines($lines);
        return Database::transaction(function () use ($supplierId, $clean, $note, $actor): array {
            $number = 'PO-' . gmdate('Ymd') . '-' . str_pad(
                (string) ((int) Database::value('SELECT COUNT(*) FROM purchase_orders') + 1), 4, '0', STR_PAD_LEFT
            );
            $id = Database::insert('purchase_orders', [
                'number' => $number,
                'supplier_id' => $supplierId,
                'status' => 'draft',
                'note' => trim((string) $note) ?: null,
                'created_by' => (int) $actor['id'],
                'created_at' => now_utc(),
                'updated_at' => now_utc(),
            ]);
            self::writeLines($id, $clean);
            AuditLog::record('purchase_order_created', 'purchase_order', $id, null, ['number' => $number]);
            return self::purchaseOrder($id);
        });
    }

    /** Starts a Draft PO from items below their low-stock threshold (P4-SUP-03). */
    public static function draftFromLowStock(int $supplierId, array $actor): array
    {
        $lines = [];
        foreach (StockService::items() as $item) {
            if ($item['is_low']) {
                $shortBy = max(1000, (int) $item['low_threshold_milli'] * 2 - $item['on_hand_milli']);
                $lines[] = [
                    'stock_item_id' => (int) $item['id'],
                    'quantity' => $shortBy / 1000,
                    'expected_unit_cost_paisa' => self::lastUnitCost((int) $item['id']),
                ];
            }
        }
        if ($lines === []) {
            throw new DomainException('Nothing is below its low-stock threshold right now.');
        }
        return self::createPurchaseOrder($supplierId, $lines, 'Created from low-stock list', $actor);
    }

    public static function lastUnitCost(int $stockItemId): int
    {
        return (int) (Database::value(
            'SELECT unit_cost_paisa FROM goods_received WHERE stock_item_id = ? ORDER BY id DESC LIMIT 1',
            [$stockItemId]
        ) ?? Database::value(
            'SELECT unit_cost_paisa FROM stock_batches WHERE stock_item_id = ? ORDER BY id DESC LIMIT 1',
            [$stockItemId]
        ) ?? 0);
    }

    public static function updateDraft(int $id, array $lines, ?string $note, array $actor): array
    {
        $po = self::purchaseOrder($id) ?? throw new DomainException('That purchase order does not exist.');
        if ($po['status'] !== 'draft') {
            throw new DomainException('Only a Draft purchase order can be edited. This one is ' . $po['status'] . '.');
        }
        $clean = self::cleanLines($lines);
        return Database::transaction(function () use ($id, $clean, $note): array {
            Database::delete('purchase_order_items', ['purchase_order_id' => $id]);
            self::writeLines($id, $clean);
            Database::update('purchase_orders', [
                'note' => trim((string) $note) ?: null, 'updated_at' => now_utc(),
            ], ['id' => $id]);
            AuditLog::record('purchase_order_updated', 'purchase_order', $id);
            return self::purchaseOrder($id);
        });
    }

    /** Status moves only forward: draft -> sent -> partly_received -> received, or cancelled. */
    public static function setStatus(int $id, string $to, array $actor): array
    {
        $po = self::purchaseOrder($id) ?? throw new DomainException('That purchase order does not exist.');
        $allowed = [
            'draft' => ['sent', 'cancelled'],
            'sent' => ['cancelled'],
            'partly_received' => [],
            'received' => [],
            'cancelled' => [],
        ];
        if (!in_array($to, $allowed[$po['status']] ?? [], true)) {
            throw new DomainException(
                'Purchase order ' . $po['number'] . ' is ' . str_replace('_', ' ', $po['status'])
                . ' and cannot become ' . str_replace('_', ' ', $to) . '.'
            );
        }
        Database::update('purchase_orders', [
            'status' => $to,
            'sent_at' => $to === 'sent' ? now_utc() : $po['sent_at'],
            'updated_at' => now_utc(),
        ], ['id' => $id]);
        AuditLog::record('purchase_order_status', 'purchase_order', $id,
            ['status' => $po['status']], ['status' => $to, 'number' => $po['number']]);
        return self::purchaseOrder($id);
    }

    /**
     * Records goods received (P4-SUP-04/05): a receipt stock movement and a
     * batch with unit cost; the PO becomes Partly received or Received.
     */
    public static function receive(
        int $purchaseOrderItemId,
        float $quantity,
        string $batchNumber,
        ?string $expiryDate,
        int $unitCostPaisa,
        array $actor
    ): array {
        return Database::transaction(function () use ($purchaseOrderItemId, $quantity, $batchNumber, $expiryDate, $unitCostPaisa, $actor): array {
            $line = Database::fetch(
                'SELECT i.*, po.status AS po_status, po.number, po.supplier_id
                 FROM purchase_order_items i JOIN purchase_orders po ON po.id = i.purchase_order_id
                 WHERE i.id = ? FOR UPDATE',
                [$purchaseOrderItemId]
            ) ?? throw new DomainException('That purchase order line does not exist.');
            if (!in_array($line['po_status'], ['sent', 'partly_received'], true)) {
                throw new DomainException(
                    'Goods can only be received on a Sent purchase order. ' . $line['number']
                    . ' is ' . str_replace('_', ' ', $line['po_status']) . '.'
                );
            }
            $milli = StockService::toMilli($quantity);
            if ($milli <= 0) {
                throw new DomainException('Received quantity must be more than zero.');
            }
            $batch = StockService::receiveBatch(
                (int) $line['stock_item_id'], $quantity, $batchNumber, $expiryDate,
                $unitCostPaisa, (int) $line['supplier_id'], $actor
            );
            $goodsId = Database::insert('goods_received', [
                'purchase_order_item_id' => $purchaseOrderItemId,
                'stock_item_id' => (int) $line['stock_item_id'],
                'batch_id' => (int) $batch['id'],
                'quantity_milli' => $milli,
                'unit_cost_paisa' => $unitCostPaisa,
                'received_by_user_id' => (int) $actor['id'],
                'received_by_name' => $actor['full_name'],
                'created_at' => now_utc(),
            ]);
            Database::run(
                'UPDATE purchase_order_items SET received_milli = received_milli + ? WHERE id = ?',
                [$milli, $purchaseOrderItemId]
            );
            $poId = (int) $line['purchase_order_id'];
            $remaining = (int) Database::value(
                'SELECT COALESCE(SUM(quantity_milli - received_milli), 0) FROM purchase_order_items WHERE purchase_order_id = ?',
                [$poId]
            );
            $status = $remaining <= 0 ? 'received' : 'partly_received';
            Database::update('purchase_orders', ['status' => $status, 'updated_at' => now_utc()], ['id' => $poId]);
            AuditLog::record('goods_received', 'purchase_order', $poId, null, [
                'number' => $line['number'], 'quantity_milli' => $milli,
                'unit_cost_paisa' => $unitCostPaisa, 'batch_number' => $batchNumber,
                'expiry_date' => $expiryDate, 'status' => $status,
            ]);
            Events::push('stock.received', ['purchase_order_id' => $poId], 'admin');
            return Database::fetch('SELECT * FROM goods_received WHERE id = ?', [$goodsId]);
        });
    }

    private static function cleanLines(array $lines): array
    {
        $clean = [];
        foreach ($lines as $line) {
            $stockId = (int) ($line['stock_item_id'] ?? 0);
            $quantity = $line['quantity'] ?? null;
            if ($stockId <= 0 || !is_numeric($quantity) || (float) $quantity <= 0) {
                continue;
            }
            if (!Database::exists('SELECT 1 FROM stock_items WHERE id = ?', [$stockId])) {
                throw new DomainException('One purchase order item does not exist.');
            }
            $clean[] = [
                'stock_item_id' => $stockId,
                'quantity_milli' => StockService::toMilli($quantity),
                'expected_unit_cost_paisa' => max(0, (int) ($line['expected_unit_cost_paisa'] ?? 0)),
            ];
        }
        if ($clean === []) {
            throw new DomainException('Add at least one item with a quantity to the purchase order.');
        }
        return $clean;
    }

    private static function writeLines(int $poId, array $lines): void
    {
        foreach ($lines as $line) {
            Database::insert('purchase_order_items', [
                'purchase_order_id' => $poId,
                'stock_item_id' => $line['stock_item_id'],
                'quantity_milli' => $line['quantity_milli'],
                'expected_unit_cost_paisa' => $line['expected_unit_cost_paisa'],
            ]);
        }
    }

    // ---------- Wastage (P4-WST) ----------

    public const WASTAGE_REASONS = ['spoiled', 'dropped', 'expired', 'overcooked', 'other'];

    public static function logWastage(array $input, array $actor): array
    {
        $reason = (string) ($input['reason'] ?? '');
        $note = trim((string) ($input['note'] ?? ''));
        if (!in_array($reason, self::WASTAGE_REASONS, true)) {
            throw new DomainException('Choose a wastage reason.');
        }
        if ($reason === 'other' && $note === '') {
            throw new DomainException('Wastage reason "other" also needs a note.');
        }
        $stockId = !empty($input['stock_item_id']) ? (int) $input['stock_item_id'] : null;
        $menuItemId = !empty($input['menu_item_id']) ? (int) $input['menu_item_id'] : null;
        if ($stockId === null && $menuItemId === null) {
            throw new DomainException('Choose a stock item or a menu item for the wastage.');
        }
        return Database::transaction(function () use ($input, $actor, $reason, $note, $stockId, $menuItemId): array {
            $movementId = null;
            $quantityMilli = 0;
            $quantityUnits = 0;
            if ($stockId !== null) {
                $item = StockService::item($stockId) ?? throw new DomainException('That stock item does not exist.');
                $quantityMilli = StockService::toMilli($input['quantity'] ?? 0);
                if ($quantityMilli <= 0) {
                    throw new DomainException('Wastage quantity must be more than zero.');
                }
                $movement = StockService::move(
                    $stockId, 'wastage', -$quantityMilli, $actor,
                    $reason . ($note !== '' ? ': ' . $note : '')
                );
                $movementId = (int) $movement['id'];
                $name = $item['name'];
                StockService::refreshAutoSoldOut();
            } else {
                $item = Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$menuItemId])
                    ?? throw new DomainException('That menu item does not exist.');
                $quantityUnits = max(1, (int) ($input['quantity'] ?? 1));
                $name = $item['name'];
                // Prepared menu-item wastage deducts its recipe ingredients.
                $need = StockService::requirementsForLines([[
                    'menu_item_id' => $menuItemId, 'quantity' => $quantityUnits, 'option_ids' => [],
                ]]);
                foreach ($need as $needStockId => $milli) {
                    StockService::move($needStockId, 'wastage', -$milli, $actor,
                        $reason . ': ' . $name . ($note !== '' ? ' — ' . $note : ''));
                }
                StockService::refreshAutoSoldOut();
            }
            $id = Database::insert('wastage_log', [
                'stock_item_id' => $stockId,
                'menu_item_id' => $menuItemId,
                'item_name' => $name,
                'quantity_milli' => $quantityMilli,
                'quantity_units' => $quantityUnits,
                'reason' => $reason,
                'note' => $note ?: null,
                'reported_by_user_id' => (int) $actor['id'],
                'reported_by_name' => $actor['full_name'],
                'movement_id' => $movementId,
                'created_at' => now_utc(),
            ]);
            AuditLog::record('wastage_logged', 'wastage', $id, null, [
                'item' => $name, 'reason' => $reason,
                'quantity_milli' => $quantityMilli, 'quantity_units' => $quantityUnits,
            ]);
            return Database::fetch('SELECT * FROM wastage_log WHERE id = ?', [$id]);
        });
    }

    public static function wastageList(int $limit = 200): array
    {
        return Database::fetchAll(
            'SELECT w.*, s.unit FROM wastage_log w
             LEFT JOIN stock_items s ON s.id = w.stock_item_id
             ORDER BY w.created_at DESC, w.id DESC LIMIT ' . (int) $limit
        );
    }

    /** Admin reviews; the original entry cannot be edited (P4-WST-02). */
    public static function reviewWastage(int $id, array $admin, ?string $comment = null): array
    {
        $entry = Database::fetch('SELECT * FROM wastage_log WHERE id = ?', [$id])
            ?? throw new DomainException('That wastage entry does not exist.');
        if ($entry['reviewed_at'] !== null) {
            throw new DomainException('That wastage entry was already reviewed.');
        }
        Database::update('wastage_log', [
            'reviewed_by_user_id' => (int) $admin['id'],
            'reviewed_by_name' => $admin['full_name'],
            'reviewed_at' => now_utc(),
            'review_comment' => trim((string) $comment) ?: null,
        ], ['id' => $id]);
        AuditLog::record('wastage_reviewed', 'wastage', $id, null, ['comment' => $comment]);
        return Database::fetch('SELECT * FROM wastage_log WHERE id = ?', [$id]);
    }

    /** Wastage report by item, reason, staff and period (P4-WST-03). */
    public static function wastageReport(?string $from = null, ?string $to = null): array
    {
        $where = '1 = 1';
        $params = [];
        if ($from) {
            [$start] = \App\Core\Clock::dayRange($from);
            $where .= ' AND w.created_at >= ?';
            $params[] = $start;
        }
        if ($to) {
            [, $end] = \App\Core\Clock::dayRange($to);
            $where .= ' AND w.created_at < ?';
            $params[] = $end;
        }
        $byReason = Database::fetchAll(
            "SELECT reason, COUNT(*) AS entries, COALESCE(SUM(quantity_milli), 0) AS quantity_milli,
                    COALESCE(SUM(quantity_units), 0) AS quantity_units
             FROM wastage_log w WHERE $where GROUP BY reason ORDER BY entries DESC",
            $params
        );
        $byItem = Database::fetchAll(
            "SELECT item_name, COUNT(*) AS entries, COALESCE(SUM(quantity_milli), 0) AS quantity_milli,
                    COALESCE(SUM(quantity_units), 0) AS quantity_units
             FROM wastage_log w WHERE $where GROUP BY item_name ORDER BY entries DESC",
            $params
        );
        $byStaff = Database::fetchAll(
            "SELECT reported_by_name, COUNT(*) AS entries FROM wastage_log w
             WHERE $where GROUP BY reported_by_name ORDER BY entries DESC",
            $params
        );
        // Cost from the latest batch unit costs of wasted stock.
        $cost = (int) Database::value(
            "SELECT COALESCE(SUM(w.quantity_milli / 1000 * COALESCE(
                        (SELECT b.unit_cost_paisa FROM stock_batches b
                         WHERE b.stock_item_id = w.stock_item_id ORDER BY b.id DESC LIMIT 1), 0)), 0)
             FROM wastage_log w WHERE $where AND w.stock_item_id IS NOT NULL",
            $params
        );
        return ['by_reason' => $byReason, 'by_item' => $byItem, 'by_staff' => $byStaff, 'cost_paisa' => $cost];
    }
}
