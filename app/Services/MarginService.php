<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/** Food cost and margin per dish (Phase 6), from recipes and the latest purchase price of each ingredient. */
final class MarginService
{
    /** @return array<int,array<string,mixed>> dishes with a recipe, lowest margin first */
    public static function dishMargins(): array
    {
        $rows = Database::fetchAll(
            'SELECT mi.id, mi.name, mi.price_paisa, ri.stock_item_id, ri.quantity_milli, si.name AS ingredient, si.unit
             FROM menu_items mi
             JOIN recipes r ON r.menu_item_id = mi.id
             JOIN recipe_ingredients ri ON ri.recipe_id = r.id
             JOIN stock_items si ON si.id = ri.stock_item_id
             WHERE mi.is_active = TRUE ORDER BY mi.id'
        );
        $costCache = [];
        $dishes = [];
        foreach ($rows as $row) {
            $sid = (int) $row['stock_item_id'];
            $costCache[$sid] ??= PurchasingService::lastUnitCost($sid);
            $line = (int) round((int) $row['quantity_milli'] * $costCache[$sid] / 1000);
            $id = (int) $row['id'];
            $dishes[$id] ??= ['id' => $id, 'name' => $row['name'], 'price_paisa' => (int) $row['price_paisa'], 'cost_paisa' => 0, 'unknown_cost' => 0, 'lines' => []];
            $dishes[$id]['cost_paisa'] += $line;
            if ($costCache[$sid] === 0) {
                $dishes[$id]['unknown_cost']++;
            }
            $dishes[$id]['lines'][] = ['ingredient' => $row['ingredient'], 'quantity_milli' => (int) $row['quantity_milli'], 'unit' => $row['unit'], 'cost_paisa' => $line];
        }
        foreach ($dishes as &$d) {
            $d['margin_paisa'] = $d['price_paisa'] - $d['cost_paisa'];
            $d['margin_percent'] = $d['price_paisa'] > 0 ? round($d['margin_paisa'] * 100 / $d['price_paisa'], 1) : 0.0;
        }
        unset($d);
        $list = array_values($dishes);
        usort($list, fn (array $a, array $b) => $a['margin_percent'] <=> $b['margin_percent']);
        return $list;
    }

    /** Purchase price history per ingredient: every goods-received line, newest first, with the change from the one before. */
    public static function priceHistory(int $limitPerItem = 12): array
    {
        $rows = Database::fetchAll(
            'SELECT g.stock_item_id, g.unit_cost_paisa, g.quantity_milli, g.created_at, si.name, si.unit, s.name AS supplier
             FROM goods_received g
             JOIN stock_items si ON si.id = g.stock_item_id
             JOIN purchase_order_items poi ON poi.id = g.purchase_order_item_id
             JOIN purchase_orders po ON po.id = poi.purchase_order_id
             LEFT JOIN suppliers s ON s.id = po.supplier_id
             ORDER BY si.name, g.id DESC'
        );
        $items = [];
        foreach ($rows as $row) {
            $sid = (int) $row['stock_item_id'];
            $items[$sid] ??= ['name' => $row['name'], 'unit' => $row['unit'], 'rows' => []];
            if (count($items[$sid]['rows']) < $limitPerItem) {
                $items[$sid]['rows'][] = $row;
            }
        }
        foreach ($items as &$item) {
            foreach ($item['rows'] as $i => &$r) {
                $prev = $item['rows'][$i + 1]['unit_cost_paisa'] ?? null;
                $r['change_paisa'] = $prev === null ? null : (int) $r['unit_cost_paisa'] - (int) $prev;
            }
            unset($r);
        }
        unset($item);
        return array_values($items);
    }
}
