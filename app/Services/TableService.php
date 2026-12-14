<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\ValidationException;
use App\Core\Validator;

/**
 * Tables and areas (P1-TBL-01, TBL-01 to 04): free-text numbers, unique among active and
 * inactive tables; renaming applies to new orders; past orders keep the number they were
 * placed with (BR-17).
 */
final class TableService
{
    public static function areas(): array
    {
        return Database::fetchAll('SELECT a.*, (SELECT COUNT(*) FROM cafe_tables t WHERE t.area_id = a.id) AS table_count FROM table_areas a ORDER BY a.sort_order, a.name');
    }

    public static function tables(bool $includeInactive = false): array
    {
        $rows = Database::fetchAll(
            'SELECT t.*, a.name AS area_name FROM cafe_tables t LEFT JOIN table_areas a ON a.id = t.area_id' . ($includeInactive ? '' : ' WHERE t.is_active = 1') . ' ORDER BY a.sort_order, a.name, t.number'
        );
        // Natural order so A2 comes before A10.
        usort($rows, fn (array $a, array $b) => strnatcasecmp((string) $a['number'], (string) $b['number']));
        return $rows;
    }

    public static function saveTable(array $input, ?int $id = null): int
    {
        $errors = Validator::check($input, [
            'number' => 'required|string|max:20',
            'area_id' => 'nullable|integer',
        ], ['number' => 'Table number']);
        $number = trim((string) ($input['number'] ?? ''));
        // A number is unique among active and inactive tables alike (TBL-01).
        $taken = Database::exists('SELECT 1 FROM cafe_tables WHERE number = ?' . ($id === null ? '' : ' AND id <> ?'), $id === null ? [$number] : [$number, $id]);
        if ($taken) {
            $errors['number'] = 'That table number is already used (active or not). Duplicate is refused.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $areaId = isset($input['area_id']) && (int) $input['area_id'] > 0 ? (int) $input['area_id'] : null;
        if ($areaId !== null && !Database::exists('SELECT 1 FROM table_areas WHERE id = ?', [$areaId])) {
            $areaId = null;
        }
        return Database::transaction(function () use ($id, $number, $areaId): int {
            if ($id === null) {
                $newId = Database::insert('cafe_tables', ['number' => $number, 'area_id' => $areaId, 'created_by' => Auth::id(), 'created_at' => now_utc(), 'updated_at' => now_utc()]);
                AuditLog::record('table_created', 'cafe_table', $newId, null, ['number' => $number, 'area_id' => $areaId]);
                return $newId;
            }
            $old = Database::fetch('SELECT * FROM cafe_tables WHERE id = ?', [$id]);
            if ($old === null) {
                throw new DomainException('That table does not exist.');
            }
            // Renaming changes the number for new orders and its table link (TBL-02).
            Database::update('cafe_tables', ['number' => $number, 'area_id' => $areaId, 'updated_at' => now_utc()], ['id' => $id]);
            AuditLog::record('table_renamed', 'cafe_table', $id, ['number' => $old['number'], 'area_id' => $old['area_id']], ['number' => $number, 'area_id' => $areaId]);
            return $id;
        });
    }

    public static function setTableActive(int $id, bool $active): void
    {
        $old = Database::fetch('SELECT * FROM cafe_tables WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That table does not exist.');
        }
        Database::update('cafe_tables', ['is_active' => $active ? 1 : 0, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'table_reactivated' : 'table_deactivated', 'cafe_table', $id, ['is_active' => (int) $old['is_active']], ['is_active' => $active ? 1 : 0]);
    }

    /** Deletes a never-used table; used tables are deactivated (ADM-08). */
    public static function deleteTable(int $id): void
    {
        $table = Database::fetch('SELECT * FROM cafe_tables WHERE id = ?', [$id]);
        if ($table === null) {
            throw new DomainException('That table does not exist.');
        }
        $used = (int) Database::value('SELECT COUNT(*) FROM orders WHERE table_id = ?', [$id]);
        if ($used > 0) {
            throw new DomainException("$used order" . ($used === 1 ? ' was' : 's were') . " placed at table {$table['number']}, so it cannot be deleted. Deactivate it instead.");
        }
        Database::transaction(function () use ($table, $id): void {
            AuditLog::record('table_deleted', 'cafe_table', $id, $table);
            Database::delete('cafe_tables', ['id' => $id]);
        });
    }

    public static function saveArea(array $input, ?int $id = null): int
    {
        Validator::validate($input, ['name' => 'required|string|max:60'], ['name' => 'Area name']);
        $name = trim((string) $input['name']);
        if ($id === null) {
            if (Database::exists('SELECT 1 FROM table_areas WHERE name = ?', [$name])) {
                throw new ValidationException(['name' => 'An area with that name already exists.'], $input);
            }
            $newId = Database::insert('table_areas', ['name' => $name, 'sort_order' => (int) Database::value('SELECT COALESCE(MAX(sort_order), -1) FROM table_areas') + 1]);
            AuditLog::record('area_created', 'table_area', $newId, null, ['name' => $name]);
            return $newId;
        }
        $old = Database::fetch('SELECT * FROM table_areas WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That area does not exist.');
        }
        if (Database::exists('SELECT 1 FROM table_areas WHERE name = ? AND id <> ?', [$name, $id])) {
            throw new ValidationException(['name' => 'An area with that name already exists.'], $input);
        }
        Database::update('table_areas', ['name' => $name], ['id' => $id]);
        AuditLog::record('area_renamed', 'table_area', $id, ['name' => $old['name']], ['name' => $name]);
        return $id;
    }

    /** Deletes an area only when no table uses it (ADM-08). */
    public static function deleteArea(int $id): void
    {
        $area = Database::fetch('SELECT * FROM table_areas WHERE id = ?', [$id]);
        if ($area === null) {
            throw new DomainException('That area does not exist.');
        }
        $used = (int) Database::value('SELECT COUNT(*) FROM cafe_tables WHERE area_id = ?', [$id]);
        if ($used > 0) {
            throw new DomainException("$used table" . ($used === 1 ? ' uses' : 's use') . ' this area. Move the tables first.');
        }
        AuditLog::record('area_deleted', 'table_area', $id, $area);
        Database::delete('table_areas', ['id' => $id]);
    }

    /**
     * The table board (TBL-03): Free, Occupied, Awaiting payment, Ready with the active
     * order total. Students see Free or Occupied only (open item O9).
     */
    public static function board(bool $staffView): array
    {
        $tables = Database::fetchAll(
            'SELECT t.id, t.number, t.is_active, a.name AS area_name FROM cafe_tables t LEFT JOIN table_areas a ON a.id = t.area_id WHERE t.is_active = 1 ORDER BY a.sort_order, a.name, t.number'
        );
        $activeOrders = Database::fetchAll(
            "SELECT table_id, status, SUM(total_paisa) AS total_paisa, COUNT(*) AS order_count, MIN(number) AS number, MAX(id) AS latest_id
             FROM orders WHERE table_id IS NOT NULL AND status IN ('placed', 'awaiting_payment', 'confirmed', 'preparing', 'ready') GROUP BY table_id, status"
        );
        $byTable = [];
        foreach ($activeOrders as $order) {
            $byTable[(int) $order['table_id']][] = $order;
        }
        $board = [];
        foreach ($tables as $table) {
            $state = 'free';
            $total = 0;
            $orderCount = 0;
            $detailStatus = null;
            $orders = $byTable[(int) $table['id']] ?? [];
            foreach ($orders as $order) {
                $total += (int) $order['total_paisa'];
                $orderCount += (int) $order['order_count'];
            }
            if ($orders !== []) {
                $worst = ['ready' => 3, 'preparing' => 2, 'confirmed' => 1, 'awaiting_payment' => 0, 'placed' => 0];
                $worstStatus = 'placed';
                foreach ($orders as $order) {
                    if (($worst[$order['status']] ?? 0) >= ($worst[$worstStatus] ?? 0)) {
                        $worstStatus = (string) $order['status'];
                    }
                }
                $detailStatus = $worstStatus;
                $state = match ($worstStatus) {
                    'ready' => 'ready',
                    'awaiting_payment', 'placed' => 'awaiting_payment',
                    default => 'occupied',
                };
            }
            if (!$staffView) {
                // Students see Free or Occupied only (open item O9): no totals,
                // no payment state, no order counts.
                $state = $state === 'free' ? 'free' : 'occupied';
                $detailStatus = null;
                $total = 0;
                $orderCount = 0;
            }
            $board[] = [
                'id' => (int) $table['id'],
                'number' => $table['number'],
                'area' => $table['area_name'],
                'state' => $state,
                'status' => $detailStatus,
                'total_paisa' => $total,
                'order_count' => $orderCount,
            ];
        }
        return $board;
    }
}
