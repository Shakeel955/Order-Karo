<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Logger;
use App\Core\Money;
use App\Core\Settings;
use App\Core\ValidationException;
use App\Core\Validator;

/**
 * Menu and master data (ADM-01 to 10, MENU-01 to 07): categories, items, option groups,
 * options, tags; images, ordering, duplication, deactivation and the delete rules.
 *
 * Rules in one place:
 *  - Records with history are deactivated, never deleted; unused records may be deleted
 *    and the full old record goes to the audit log first (ADM-08).
 *  - A category with items cannot be deleted (ADM-09).
 *  - Edits to in-use records apply to new orders only; orders keep their copies (BR-17, ADM-10).
 *  - A price change above the approval threshold is queued for a second Admin (ERP-01; the
 *    queue table arrives in Phase 3, so until then the change applies and is flagged).
 */
final class MenuService
{
    // ---------- Categories (ADM-09, P1-MENU-01) ----------

    public static function categories(bool $includeInactive = false): array
    {
        $where = $includeInactive ? '' : 'WHERE c.is_active = TRUE';
        return Database::fetchAll(
            "SELECT c.*, (SELECT COUNT(*) FROM menu_items mi WHERE mi.category_id = c.id AND mi.is_active = TRUE) AS item_count
             FROM menu_categories c $where ORDER BY c.sort_order, c.name"
        );
    }

    public static function saveCategory(array $input, ?int $id = null): int
    {
        Validator::validate($input, ['name' => 'required|string|max:60'], ['name' => 'Category name']);
        $name = trim((string) $input['name']);
        $old = $id === null ? null : Database::fetch('SELECT * FROM menu_categories WHERE id = ?', [$id]);
        if ($id !== null && $old === null) {
            throw new DomainException('That category does not exist.');
        }
        $duplicate = Database::exists('SELECT 1 FROM menu_categories WHERE name = ?' . ($id === null ? '' : ' AND id <> ?'), $id === null ? [$name] : [$name, $id]);
        if ($duplicate) {
            throw new ValidationException(['name' => 'A category with that name already exists.'], $input);
        }
        return Database::transaction(function () use ($input, $id, $name, $old): int {
            if ($id === null) {
                $max = (int) Database::value('SELECT COALESCE(MAX(sort_order), -1) FROM menu_categories');
                $newId = Database::insert('menu_categories', ['name' => $name, 'name_ur' => trim((string) ($input['name_ur'] ?? '')) ?: null, 'sort_order' => $max + 1, 'created_by' => Auth::id(), 'created_at' => now_utc(), 'updated_at' => now_utc()]);
                AuditLog::record('category_created', 'menu_category', $newId, null, ['name' => $name]);
                return $newId;
            }
            Database::update('menu_categories', ['name' => $name, 'name_ur' => array_key_exists('name_ur', $input) ? (trim((string) $input['name_ur']) ?: null) : ($old['name_ur'] ?? null), 'updated_at' => now_utc()], ['id' => $id]);
            AuditLog::record('category_updated', 'menu_category', $id, ['name' => $old['name']], ['name' => $name]);
            return $id;
        });
    }

    public static function setCategoryHidden(int $id, bool $hidden): void
    {
        $old = Database::fetch('SELECT id, name, is_hidden FROM menu_categories WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That category does not exist.');
        }
        Database::update('menu_categories', ['is_hidden' => $hidden, 'updated_at' => now_utc()], ['id' => $id]);
        // A hidden category and its items disappear from the customer menu at once (P1-MENU-01).
        Database::update('menu_items', ['updated_at' => now_utc()], ['category_id' => $id]);
        AuditLog::record('category_hidden_changed', 'menu_category', $id, ['is_hidden' => (int) $old['is_hidden']], ['is_hidden' => $hidden]);
    }

    /** Deactivate hides the record everywhere; restore brings it back (ADM-01, ADM-06). */
    public static function setCategoryActive(int $id, bool $active): void
    {
        $old = Database::fetch('SELECT id, name, is_active FROM menu_categories WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That category does not exist.');
        }
        Database::update('menu_categories', ['is_active' => $active, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'category_restored' : 'category_deactivated', 'menu_category', $id, ['is_active' => (int) $old['is_active']], ['is_active' => $active]);
    }

    /** Deletes only a never-used category; one with items is refused and Deactivate is offered (ADM-08, ADM-09). */
    public static function deleteCategory(int $id): void
    {
        $category = Database::fetch('SELECT * FROM menu_categories WHERE id = ?', [$id]);
        if ($category === null) {
            throw new DomainException('That category does not exist.');
        }
        $items = (int) Database::value('SELECT COUNT(*) FROM menu_items WHERE category_id = ?', [$id]);
        if ($items > 0) {
            throw new DomainException("This category has $items item" . ($items === 1 ? '' : 's') . ', so it cannot be deleted. Move the items or deactivate the category instead.');
        }
        Database::transaction(function () use ($category, $id): void {
            AuditLog::record('category_deleted', 'menu_category', $id, $category);
            Database::delete('menu_categories', ['id' => $id]);
        });
    }

    // ---------- Items (P1-MENU-02, ADM-02, ADM-05, ADM-10) ----------

    /** Items for the admin list, optionally filtered by category. */
    public static function itemsForAdmin(?int $categoryId = null, bool $includeInactive = false): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($categoryId !== null) {
            $where[] = 'mi.category_id = ?';
            $params[] = $categoryId;
        }
        if (!$includeInactive) {
            $where[] = 'mi.is_active = TRUE';
        }
        return Database::fetchAll(
            'SELECT mi.*, c.name AS category_name FROM menu_items mi
             JOIN menu_categories c ON c.id = mi.category_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY c.sort_order, mi.sort_order, mi.name',
            $params
        );
    }

    public static function saveItem(array $input, ?int $id = null): int
    {
        $errors = self::checkItem($input, $id);
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $categoryId = (int) $input['category_id'];
        $price = Money::toPaisa((string) $input['price']);
        $source = $input['fulfilment_source'];
        $old = $id === null ? null : Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$id]);
        if ($id !== null && $old === null) {
            throw new DomainException('That item does not exist.');
        }

        // A large price change waits for a second Admin (ERP-01). The whole
        // update is held so nothing applies half-way. This runs BEFORE the
        // transaction: throwing inside it would roll back the approval row.
        if ($id !== null && $old !== null && empty($input['_approved_price_change'])
            && (int) $old['price_paisa'] > 0
            && abs($price - (int) $old['price_paisa']) / (int) $old['price_paisa'] * 100 > Settings::int('price_change_approval_pct')) {
            $admin = Auth::user();
            if ($admin !== null) {
                $payloadInput = $input;
                unset($payloadInput['_approved_price_change']);
                ApprovalService::request(
                    'price_change', $admin,
                    'Price of ' . $old['name'] . ' from ' . money($old['price_paisa']) . ' to ' . money($price),
                    abs($price - (int) $old['price_paisa']), null,
                    ['menu_item_id' => $id, 'input' => $payloadInput]
                );
                throw new DomainException(
                    'That price change is more than ' . Settings::int('price_change_approval_pct')
                    . '%, so it is waiting for a second Admin in Admin → Approvals. Nothing was changed yet.'
                );
            }
        }

        return Database::transaction(function () use ($input, $id, $categoryId, $price, $source, $old): int {
            $fields = [
                'category_id' => $categoryId,
                'name' => trim((string) $input['name']),
                'description' => trim((string) ($input['description'] ?? '')) ?: null,
                'price_paisa' => $price,
                'fulfilment_source' => $source,
                'availability' => in_array($input['availability'] ?? '', ['app_and_counter', 'counter_only'], true) ? $input['availability'] : 'app_and_counter',
                'is_counter_shelf' => !empty($input['is_counter_shelf']),
                'barcode' => trim((string) ($input['barcode'] ?? '')) ?: null,
                'name_ur' => array_key_exists('name_ur', $input) ? (trim((string) $input['name_ur']) ?: null) : ($old['name_ur'] ?? null),
                'description_ur' => array_key_exists('description_ur', $input) ? (trim((string) $input['description_ur']) ?: null) : ($old['description_ur'] ?? null),
                'stock_item_id' => !empty($input['stock_item_id']) ? (int) $input['stock_item_id'] : null,
                'updated_at' => now_utc(),
            ];
            if ($fields['barcode'] !== null && Database::exists('SELECT 1 FROM menu_items WHERE barcode = ?' . ($id === null ? '' : ' AND id <> ?'), $id === null ? [$fields['barcode']] : [$fields['barcode'], $id])) {
                throw new ValidationException(['barcode' => 'That barcode is already used by another item.'], $input);
            }

            if ($id === null) {
                $max = (int) Database::value('SELECT COALESCE(MAX(sort_order), -1) FROM menu_items WHERE category_id = ?', [$categoryId]);
                $fields['sort_order'] = $max + 1;
                $fields['created_by'] = Auth::id();
                $fields['created_at'] = now_utc();
                $newId = Database::insert('menu_items', $fields);
                self::syncItemRelations($newId, $input);
                AuditLog::record('item_created', 'menu_item', $newId, null, ['name' => $fields['name'], 'price_paisa' => $price, 'category_id' => $categoryId, 'source' => $source]);
                return $newId;
            }

            Database::update('menu_items', $fields, ['id' => $id]);
            self::syncItemRelations($id, $input);
            AuditLog::record('item_updated', 'menu_item', $id, self::itemSnapshot($old), ['name' => $fields['name'], 'price_paisa' => $price, 'category_id' => $categoryId, 'source' => $source]);
            return $id;
        });
    }

    /** Options and tags arrive as lists of ids: rewrite the link tables to match. */
    private static function syncItemRelations(int $itemId, array $input): void
    {
        $groups = array_values(array_unique(array_filter(array_map('intval', (array) ($input['option_group_ids'] ?? [])))));
        foreach ($groups as $groupId) {
            if (!Database::exists('SELECT 1 FROM option_groups WHERE id = ?', [$groupId])) {
                throw new ValidationException(['option_group_ids' => 'One of the chosen option groups does not exist.'], $input);
            }
        }
        $tags = array_values(array_unique(array_filter(array_map('intval', (array) ($input['tag_ids'] ?? [])))));
        foreach ($tags as $tagId) {
            if (!Database::exists('SELECT 1 FROM item_tags WHERE id = ?', [$tagId])) {
                throw new ValidationException(['tag_ids' => 'One of the chosen tags does not exist.'], $input);
            }
        }
        Database::delete('menu_item_option_groups', ['item_id' => $itemId]);
        foreach ($groups as $order => $groupId) {
            Database::insertNoId('menu_item_option_groups', ['item_id' => $itemId, 'group_id' => $groupId, 'sort_order' => $order]);
        }
        Database::delete('menu_item_tags', ['item_id' => $itemId]);
        foreach ($tags as $tagId) {
            Database::insertNoId('menu_item_tags', ['item_id' => $itemId, 'tag_id' => $tagId]);
        }
    }

    private static function checkItem(array $input, ?int $id): array
    {
        $errors = Validator::check($input, [
            'name' => 'required|string|max:100',
            'category_id' => 'required|integer',
            'price' => 'required|string|max:20',
            'fulfilment_source' => 'required|in:kitchen,inventory',
            'description' => 'nullable|string|max:500',
            'barcode' => 'nullable|string|max:64',
        ], ['name' => 'Item name', 'category_id' => 'Category', 'price' => 'Price', 'fulfilment_source' => 'Fulfilment source']);
        $price = Money::toPaisa((string) ($input['price'] ?? ''));
        if ($price <= 0) {
            $errors['price'] = 'The price must be above zero.';
        }
        if (!Database::exists('SELECT 1 FROM menu_categories WHERE id = ?', [(int) ($input['category_id'] ?? 0)])) {
            $errors['category_id'] = 'Choose a category.';
        }
        return $errors;
    }

    /** Applies a price change a second Admin approved (ERP-01). */
    public static function applyApprovedPriceChange(array $payload, array $admin): int
    {
        $input = (array) ($payload['input'] ?? []);
        $input['_approved_price_change'] = true;
        return self::saveItem($input, (int) $payload['menu_item_id']);
    }

    /** Urdu name when the customer language is Urdu, else English (P4-I18N-02). */
    public static function displayName(array $row): string
    {
        if (\App\Core\I18n::locale() === 'ur' && !empty($row['name_ur'])) {
            return (string) $row['name_ur'];
        }
        return (string) ($row['name'] ?? '');
    }

    public static function displayDescription(array $row): string
    {
        if (\App\Core\I18n::locale() === 'ur' && !empty($row['description_ur'])) {
            return (string) $row['description_ur'];
        }
        return (string) ($row['description'] ?? '');
    }

    /** Copies an item with its options and tags; the name gets a "(copy)" suffix (ADM-05). */
    public static function duplicateItem(int $id): int
    {
        $item = Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$id]);
        if ($item === null) {
            throw new DomainException('That item does not exist.');
        }
        return Database::transaction(function () use ($item): int {
            $name = self::copyName((string) $item['name']);
            $newId = Database::insert('menu_items', [
                'category_id' => $item['category_id'], 'name' => $name,
                'description' => $item['description'], 'price_paisa' => $item['price_paisa'],
                'image_path' => null, 'thumb_path' => null,
                'fulfilment_source' => $item['fulfilment_source'],
                'availability' => $item['availability'], 'is_counter_shelf' => $item['is_counter_shelf'],
                'barcode' => null,
                'manual_sold_out' => $item['manual_sold_out'],
                'is_active' => $item['is_active'],
                'sort_order' => (int) Database::value('SELECT COALESCE(MAX(sort_order), -1) FROM menu_items WHERE category_id = ?', [$item['category_id']]) + 1,
                'created_by' => Auth::id(), 'created_at' => now_utc(), 'updated_at' => now_utc(),
            ]);
            foreach (Database::fetchAll('SELECT group_id FROM menu_item_option_groups WHERE item_id = ?', [$item['id']]) as $i => $row) {
                Database::insertNoId('menu_item_option_groups', ['item_id' => $newId, 'group_id' => (int) $row['group_id'], 'sort_order' => $i]);
            }
            foreach (Database::fetchAll('SELECT tag_id FROM menu_item_tags WHERE item_id = ?', [$item['id']]) as $row) {
                Database::insertNoId('menu_item_tags', ['item_id' => $newId, 'tag_id' => (int) $row['tag_id']]);
            }
            AuditLog::record('item_duplicated', 'menu_item', $newId, null, ['from' => (int) $item['id'], 'name' => $name]);
            return $newId;
        });
    }

    private static function copyName(string $name): string
    {
        $suffix = ' (copy)';
        return mb_strlen($name) + mb_strlen($suffix) <= 100 ? $name . $suffix : mb_substr($name, 0, 100 - mb_strlen($suffix)) . $suffix;
    }

    public static function setItemActive(int $id, bool $active): void
    {
        $old = Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That item does not exist.');
        }
        Database::update('menu_items', ['is_active' => $active, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'item_restored' : 'item_deactivated', 'menu_item', $id, self::itemSnapshot($old), ['is_active' => $active]);
    }

    /** Manual sold-out toggle. Kitchen Staff use the same column (P1-KDS-07, BR-09). */
    public static function setItemSoldOut(int $id, bool $soldOut, ?string $actorName = null): void
    {
        $old = Database::fetch('SELECT id, name, manual_sold_out FROM menu_items WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That item does not exist.');
        }
        Database::update('menu_items', ['manual_sold_out' => $soldOut, 'updated_at' => now_utc()], ['id' => $id]);
        \App\Core\Events::push('menu.changed', ['item_id' => $id, 'sold_out' => $soldOut], 'all');
        AuditLog::record('item_sold_out_changed', 'menu_item', $id, ['manual_sold_out' => (int) $old['manual_sold_out']], ['manual_sold_out' => $soldOut], $actorName === null ? null : ['name' => $actorName]);
    }

    /** Deletes only a never-ordered item (ADM-08). */
    public static function deleteItem(int $id): void
    {
        $item = Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$id]);
        if ($item === null) {
            throw new DomainException('That item does not exist.');
        }
        $used = (int) Database::value('SELECT COUNT(*) FROM order_items WHERE menu_item_id = ?', [$id])
            + (int) Database::value('SELECT COUNT(*) FROM cart_items WHERE menu_item_id = ?', [$id]);
        if ($used > 0) {
            throw new DomainException("This item is used in $used record" . ($used === 1 ? '' : 's') . ', so it cannot be deleted. Deactivating hides it from the menu and keeps past orders and receipts as they were.');
        }
        Database::transaction(function () use ($item, $id): void {
            AuditLog::record('item_deleted', 'menu_item', $id, self::itemSnapshot($item));
            Database::delete('menu_items', ['id' => $id]);
        });
    }

    /** Reorder categories or items by id list (ADM-03). $type is 'category' or 'item'. */
    public static function reorder(string $type, array $ids): void
    {
        $table = $type === 'category' ? 'menu_categories' : ($type === 'item' ? 'menu_items' : null);
        if ($table === null) {
            throw new DomainException('Unknown reorder type.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        Database::transaction(function () use ($table, $ids, $type): void {
            if ($type === 'item') {
                // Item order is per category: renumber inside each category only,
                // in the order the ids were given, never across categories.
                $counters = [];
                foreach ($ids as $id) {
                    $categoryId = Database::value('SELECT category_id FROM menu_items WHERE id = ?', [$id]);
                    if ($categoryId === null) continue;
                    $order = $counters[(int) $categoryId] ?? 0;
                    $counters[(int) $categoryId] = $order + 1;
                    Database::update($table, ['sort_order' => $order, 'updated_at' => now_utc()], ['id' => $id]);
                }
            } else {
                foreach ($ids as $order => $id) {
                    Database::update($table, ['sort_order' => $order, 'updated_at' => now_utc()], ['id' => $id]);
                }
            }
            AuditLog::record('reordered', $type === 'category' ? 'menu_category' : 'menu_item', null, null, ['order' => $ids]);
        });
    }

    // ---------- Option groups and options (P1-MENU-06) ----------

    public static function optionGroups(bool $includeInactive = false): array
    {
        $groups = Database::fetchAll('SELECT * FROM option_groups' . ($includeInactive ? '' : ' WHERE is_active = TRUE') . ' ORDER BY sort_order, name');
        foreach ($groups as &$group) {
            $group['options'] = Database::fetchAll('SELECT * FROM options WHERE group_id = ?' . ($includeInactive ? '' : ' AND is_active = TRUE') . ' ORDER BY sort_order, name', [(int) $group['id']]);
        }
        return $groups;
    }

    public static function saveGroup(array $input, ?int $id = null): int
    {
        $errors = Validator::check($input, ['name' => 'required|string|max:60', 'selection' => 'required|in:single,multiple'], ['name' => 'Group name']);
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $name = trim((string) $input['name']);
        return Database::transaction(function () use ($input, $id, $name): int {
            if ($id === null) {
                if (Database::exists('SELECT 1 FROM option_groups WHERE name = ?', [$name])) {
                    throw new ValidationException(['name' => 'An option group with that name already exists.'], $input);
                }
                $max = (int) Database::value('SELECT COALESCE(MAX(sort_order), -1) FROM option_groups');
                $newId = Database::insert('option_groups', [
                    'name' => $name, 'name_ur' => trim((string) ($input['name_ur'] ?? '')) ?: null, 'selection' => (string) $input['selection'],
                    'is_required' => !empty($input['is_required']),
                    'created_by' => Auth::id(), 'created_at' => now_utc(), 'updated_at' => now_utc(), 'sort_order' => $max + 1,
                ]);
                AuditLog::record('option_group_created', 'option_group', $newId, null, ['name' => $name]);
                return $newId;
            }
            $old = Database::fetch('SELECT * FROM option_groups WHERE id = ?', [$id]);
            if ($old === null) {
                throw new DomainException('That option group does not exist.');
            }
            if (Database::exists('SELECT 1 FROM option_groups WHERE name = ? AND id <> ?', [$name, $id])) {
                throw new ValidationException(['name' => 'An option group with that name already exists.'], $input);
            }
            Database::update('option_groups', [
                'name' => $name, 'name_ur' => array_key_exists('name_ur', $input) ? (trim((string) $input['name_ur']) ?: null) : ($old['name_ur'] ?? null), 'selection' => (string) $input['selection'],
                'is_required' => !empty($input['is_required']), 'updated_at' => now_utc(),
            ], ['id' => $id]);
            AuditLog::record('option_group_updated', 'option_group', $id, ['name' => $old['name'], 'selection' => $old['selection'], 'is_required' => (int) $old['is_required']], ['name' => $name, 'selection' => $input['selection'], 'is_required' => !empty($input['is_required'])]);
            return $id;
        });
    }

    public static function saveOption(array $input, int $groupId, ?int $id = null): int
    {
        $errors = Validator::check($input, ['name' => 'required|string|max:60', 'price_add_on' => 'nullable|string|max:20'], ['name' => 'Option name']);
        if ($errors !== []) {
            throw new ValidationException($errors, $input);
        }
        $paisa = Money::toPaisa((string) ($input['price_add_on'] ?? '0'));
        if ($paisa < 0) {
            throw new ValidationException(['price_add_on' => 'The add-on price cannot be negative.'], $input);
        }
        if (!Database::exists('SELECT 1 FROM option_groups WHERE id = ?', [$groupId])) {
            throw new DomainException('That option group does not exist.');
        }
        if ($id === null) {
            $max = (int) Database::value('SELECT COALESCE(MAX(sort_order), -1) FROM options WHERE group_id = ?', [$groupId]);
            $newId = Database::insert('options', ['group_id' => $groupId, 'name' => trim((string) $input['name']), 'name_ur' => trim((string) ($input['name_ur'] ?? '')) ?: null, 'price_add_on_paisa' => $paisa, 'sort_order' => $max + 1]);
            AuditLog::record('option_created', 'option', $newId, null, ['name' => trim((string) $input['name']), 'price_add_on_paisa' => $paisa, 'group_id' => $groupId]);
            return $newId;
        }
        $old = Database::fetch('SELECT * FROM options WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That option does not exist.');
        }
        Database::update('options', ['name' => trim((string) $input['name']), 'name_ur' => array_key_exists('name_ur', $input) ? (trim((string) $input['name_ur']) ?: null) : ($old['name_ur'] ?? null), 'price_add_on_paisa' => $paisa], ['id' => $id]);
        AuditLog::record('option_updated', 'option', $id, ['name' => $old['name'], 'price_add_on_paisa' => (int) $old['price_add_on_paisa']], ['name' => $input['name'], 'price_add_on_paisa' => $paisa]);
        return $id;
    }

    public static function deleteOption(int $id): void
    {
        $option = Database::fetch(
            'SELECT o.*, (SELECT COUNT(*) FROM order_item_options oio
                           JOIN option_groups g ON g.id = o.group_id
                           WHERE oio.option_name = o.name AND oio.group_name = g.name) AS used
             FROM options o WHERE o.id = ?', [$id]);
        if ($option === null) {
            return;
        }
        if ((int) $option['used'] > 0) {
            // Past orders keep their option copies, so the option row itself is deactivated (BR-17).
            Database::update('options', ['is_active' => false], ['id' => $id]);
            AuditLog::record('option_deactivated', 'option', $id, null, ['reason' => 'used in past orders']);
            return;
        }
        AuditLog::record('option_deleted', 'option', $id, $option);
        Database::delete('options', ['id' => $id]);
    }

    public static function setGroupActive(int $id, bool $active): void
    {
        $old = Database::fetch('SELECT * FROM option_groups WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That option group does not exist.');
        }
        Database::update('option_groups', ['is_active' => $active, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'option_group_restored' : 'option_group_deactivated', 'option_group', $id, null, ['is_active' => $active]);
    }

    /** Deletes only a group no item offers (ADM-08). */
    public static function deleteGroup(int $id): void
    {
        $group = Database::fetch('SELECT * FROM option_groups WHERE id = ?', [$id]);
        if ($group === null) {
            throw new DomainException('That option group does not exist.');
        }
        $used = (int) Database::value('SELECT COUNT(*) FROM menu_item_option_groups WHERE group_id = ?', [$id]);
        if ($used > 0) {
            throw new DomainException("$used item" . ($used === 1 ? ' offers' : 's offer') . ' this group, so it cannot be deleted. Deactivate it instead.');
        }
        Database::transaction(function () use ($group, $id): void {
            AuditLog::record('option_group_deleted', 'option_group', $id, $group);
            Database::delete('option_groups', ['id' => $id]);
        });
    }

    // ---------- Tags (P1-MENU-04) ----------

    public static function tags(): array
    {
        return Database::fetchAll('SELECT t.*, (SELECT COUNT(*) FROM menu_item_tags mit WHERE mit.tag_id = t.id) AS item_count FROM item_tags t ORDER BY t.sort_order, t.name');
    }

    public static function saveTag(array $input, ?int $id = null): int
    {
        Validator::validate($input, ['name' => 'required|string|max:40'], ['name' => 'Tag name']);
        $name = trim((string) $input['name']);
        if ($id === null) {
            if (Database::exists('SELECT 1 FROM item_tags WHERE name = ?', [$name])) {
                throw new ValidationException(['name' => 'That tag already exists.'], $input);
            }
            return Database::insert('item_tags', ['name' => $name, 'name_ur' => trim((string) ($input['name_ur'] ?? '')) ?: null, 'sort_order' => (int) Database::value('SELECT COALESCE(MAX(sort_order), -1) FROM item_tags') + 1]);
        }
        $old = Database::fetch('SELECT * FROM item_tags WHERE id = ?', [$id]);
        if ($old === null) {
            throw new DomainException('That tag does not exist.');
        }
        if (Database::exists('SELECT 1 FROM item_tags WHERE name = ? AND id <> ?', [$name, $id])) {
            throw new ValidationException(['name' => 'That tag already exists.'], $input);
        }
        Database::update('item_tags', ['name' => $name, 'name_ur' => array_key_exists('name_ur', $input) ? (trim((string) $input['name_ur']) ?: null) : ($old['name_ur'] ?? null)], ['id' => $id]);
        AuditLog::record('tag_updated', 'item_tag', $id, ['name' => $old['name']], ['name' => $name]);
        return $id;
    }

    public static function deleteTag(int $id): void
    {
        $tag = Database::fetch('SELECT * FROM item_tags WHERE id = ?', [$id]);
        if ($tag === null) {
            return;
        }
        $used = (int) Database::value('SELECT COUNT(*) FROM menu_item_tags WHERE tag_id = ?', [$id]);
        if ($used > 0) {
            throw new DomainException("This tag is on $used item" . ($used === 1 ? '' : 's') . ', so it cannot be deleted. Remove it from those items first.');
        }
        Database::transaction(function () use ($tag, $id): void {
            AuditLog::record('tag_deleted', 'item_tag', $id, $tag);
            Database::delete('item_tags', ['id' => $id]);
        });
    }


    // ---------- Customer and counter catalog (P1-MENU-03 to 06, CTR-03 to 05) ----------

    /**
     * Menu grouped by category for a selling screen.
     * Customer menu: active, shown categories only, no counter-only items.
     * Counter menu: hidden categories still sell here (plan assumption 1);
     * deactivated records sell nowhere. Sold-out items are shown but cannot be added.
     * Filters combine: search text, category id, tag id (P1-MENU-05).
     */
    public static function catalog(bool $counter = false, string $q = '', ?int $categoryId = null, ?int $tagId = null): array
    {
        $where = ['mi.is_active = TRUE', 'c.is_active = TRUE'];
        $params = [];
        if (!$counter) {
            $where[] = 'c.is_hidden = FALSE';
            $where[] = "mi.availability <> 'counter_only'";
        }
        if ($q !== '') {
            $where[] = '(mi.name LIKE ? OR mi.description LIKE ? OR mi.barcode = ?)';
            array_push($params, "%$q%", "%$q%", $q);
        }
        if ($categoryId !== null && $categoryId > 0) {
            $where[] = 'mi.category_id = ?';
            $params[] = $categoryId;
        }
        if ($tagId !== null && $tagId > 0) {
            $where[] = 'EXISTS (SELECT 1 FROM menu_item_tags mit WHERE mit.item_id = mi.id AND mit.tag_id = ?)';
            $params[] = $tagId;
        }
        $items = Database::fetchAll(
            'SELECT mi.*, c.name AS category_name, c.is_hidden AS category_hidden
             FROM menu_items mi JOIN menu_categories c ON c.id = mi.category_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY c.sort_order, c.name, mi.sort_order, mi.name',
            $params
        );
        $items = self::withTagsAndGroups($items);
        $grouped = [];
        foreach ($items as $item) {
            $grouped[(int) $item['category_id']] ??= [
                'id' => (int) $item['category_id'],
                'name' => $item['category_name'],
                'is_hidden' => (int) $item['category_hidden'],
                'items' => [],
            ];
            $grouped[(int) $item['category_id']]['items'][] = $item;
        }
        return array_values($grouped);
    }

    /** One item with tags and option groups, or null when it cannot be shown on that screen. */
    public static function itemForSale(int $id, bool $counter = false): ?array
    {
        $item = Database::fetch(
            'SELECT mi.*, c.name AS category_name, c.is_hidden AS category_hidden, c.is_active AS category_active
             FROM menu_items mi JOIN menu_categories c ON c.id = mi.category_id WHERE mi.id = ?',
            [$id]
        );
        if ($item === null || !(int) $item['is_active'] || !(int) $item['category_active']) {
            return null;
        }
        if (!$counter && ((int) $item['category_hidden'] || $item['availability'] === 'counter_only')) {
            return null;
        }
        return self::withTagsAndGroups([$item])[0];
    }

    public static function isSoldOut(array $item): bool
    {
        return (bool) ((int) ($item['manual_sold_out'] ?? 0) || (int) ($item['auto_sold_out'] ?? 0));
    }

    /** Shelf (Quick Add) items for the counter, grouped by category (CTR-01). */
    public static function shelfItems(): array
    {
        $items = Database::fetchAll(
            'SELECT mi.*, c.name AS category_name FROM menu_items mi
             JOIN menu_categories c ON c.id = mi.category_id
             WHERE mi.is_active = TRUE AND c.is_active = TRUE AND mi.is_counter_shelf = TRUE
             ORDER BY c.sort_order, mi.sort_order, mi.name'
        );
        return self::withTagsAndGroups($items);
    }

    /** Barcode lookup for the counter (CTR-03). Null means "Item not found". */
    public static function byBarcode(string $barcode): ?array
    {
        $id = Database::value('SELECT id FROM menu_items WHERE barcode = ? AND is_active = TRUE', [trim($barcode)]);
        return $id === null ? null : self::itemForSale((int) $id, true);
    }

    /** Attaches 'tags' (list of names) and 'option_groups' (with options) to item rows. */
    public static function withTagsAndGroups(array $items): array
    {
        if ($items === []) {
            return [];
        }
        $ids = array_map(fn (array $i) => (int) $i['id'], $items);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $tags = [];
        foreach (Database::fetchAll(
            "SELECT mit.item_id, t.id, t.name FROM menu_item_tags mit JOIN item_tags t ON t.id = mit.tag_id WHERE mit.item_id IN ($marks) ORDER BY t.sort_order, t.name",
            $ids
        ) as $row) {
            $tags[(int) $row['item_id']][] = ['id' => (int) $row['id'], 'name' => $row['name']];
        }
        $groups = [];
        foreach (Database::fetchAll(
            "SELECT miog.item_id, g.id, g.name, g.selection, g.is_required
             FROM menu_item_option_groups miog JOIN option_groups g ON g.id = miog.group_id
             WHERE miog.item_id IN ($marks) AND g.is_active = TRUE ORDER BY miog.sort_order, g.sort_order, g.name",
            $ids
        ) as $row) {
            $groups[(int) $row['item_id']][(int) $row['id']] = [
                'id' => (int) $row['id'], 'name' => $row['name'], 'selection' => $row['selection'],
                'is_required' => (int) $row['is_required'], 'options' => [],
            ];
        }
        $groupIds = [];
        foreach ($groups as $byItem) {
            foreach ($byItem as $groupId => $_) {
                $groupIds[$groupId] = true;
            }
        }
        if ($groupIds !== []) {
            $gids = array_keys($groupIds);
            $gmarks = implode(',', array_fill(0, count($gids), '?'));
            $options = [];
            foreach (Database::fetchAll(
                "SELECT * FROM options WHERE group_id IN ($gmarks) AND is_active = TRUE ORDER BY sort_order, name",
                $gids
            ) as $option) {
                $options[(int) $option['group_id']][] = [
                    'id' => (int) $option['id'], 'name' => $option['name'],
                    'price_add_on_paisa' => (int) $option['price_add_on_paisa'],
                ];
            }
            foreach ($groups as $itemId => $byItem) {
                foreach ($byItem as $groupId => $group) {
                    $groups[$itemId][$groupId]['options'] = $options[$groupId] ?? [];
                }
            }
        }
        foreach ($items as &$item) {
            $item['tags'] = $tags[(int) $item['id']] ?? [];
            $item['option_groups'] = array_values($groups[(int) $item['id']] ?? []);
            $item['sold_out'] = self::isSoldOut($item);
        }
        return $items;
    }

    /**
     * Validates chosen option ids against the item's groups (P1-MENU-06).
     * Returns [chosen options with group names, add-on total in paisa].
     */
    public static function resolveOptions(array $item, array $optionIds): array
    {
        $optionIds = array_values(array_unique(array_filter(array_map('intval', $optionIds))));
        $chosen = [];
        $total = 0;
        $seen = [];
        foreach ($item['option_groups'] ?? [] as $group) {
            $picked = [];
            foreach ($group['options'] as $option) {
                if (in_array($option['id'], $optionIds, true)) {
                    $picked[] = $option;
                    $seen[] = $option['id'];
                }
            }
            if ($group['selection'] === 'single' && count($picked) > 1) {
                throw new DomainException('Choose only one option for ' . $group['name'] . '.');
            }
            if ((int) $group['is_required'] && $picked === []) {
                throw new DomainException('Please choose an option for ' . $group['name'] . ' before adding ' . $item['name'] . '.');
            }
            foreach ($picked as $option) {
                $chosen[] = [
                    'group_id' => (int) $group['id'], 'group_name' => $group['name'],
                    'option_id' => (int) $option['id'], 'option_name' => $option['name'],
                    'price_add_on_paisa' => (int) $option['price_add_on_paisa'],
                ];
                $total += (int) $option['price_add_on_paisa'];
            }
        }
        if (array_diff($optionIds, $seen) !== []) {
            throw new DomainException('One of the chosen options is not available for ' . $item['name'] . '.');
        }
        return [$chosen, $total];
    }

    // ---------- Images (ADM-02) ----------

    /** Stores an uploaded image, makes the card-sized copy when GD is available, and returns both paths. */
    public static function storeImage(array $file): array
    {
        $maxKb = (int) Config::get('uploads.image_max_kb');
        $types = (array) Config::get('uploads.image_types');
        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $extension = $extension === 'jpeg' ? 'jpg' : $extension;
        if (!in_array($extension, $types, true)) {
            throw new ValidationException(['image' => 'The image must be a JPG, PNG or WebP file.'], []);
        }
        if ((int) $file['size'] > $maxKb * 1024) {
            throw new ValidationException(['image' => 'The image must be 2 MB or smaller.'], []);
        }
        if (($info = @getimagesize((string) $file['tmp_name'])) === false) {
            throw new ValidationException(['image' => 'That file is not a readable image.'], []);
        }
        $mimeTypes = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if (($info['mime'] ?? '') !== ($mimeTypes[$extension] ?? '')) {
            throw new ValidationException(['image' => 'The file contents do not match its extension. Upload a real JPG, PNG or WebP image.'], []);
        }
        if ((int) $info[0] * (int) $info[1] > 25000000) {
            throw new ValidationException(['image' => 'That image is too large in pixels. Resize it to under 25 megapixels and try again.'], []);
        }
        // Work in the temp folder (Vercel has no persistent disk), then hand the files to the storage driver.
        $name = 'item-' . bin2hex(random_bytes(8)) . '.' . $extension;
        $work = sys_get_temp_dir() . '/' . $name;
        if (!@move_uploaded_file((string) $file['tmp_name'], $work) && !@copy((string) $file['tmp_name'], $work)) {
            throw new DomainException('The image could not be processed. Please try again.');
        }
        $mime = $mimeTypes[$extension];
        $storage = \App\Services\Storage\Storage::driver();
        $result = ['image_path' => $name, 'thumb_path' => null];
        $thumbWork = null;
        if (function_exists('imagecreatetruecolor')) {
            try {
                // Detail image capped at image_max_width; card thumb at thumb_width.
                $detail = self::resized($work, $extension, (int) Config::get('uploads.image_max_width'));
                if ($detail !== null && imagesx($detail) < $info[0]) {
                    self::saveImage($detail, $work, $extension);
                }
                $thumb = self::resized($work, $extension, (int) Config::get('uploads.thumb_width'));
                if ($thumb !== null) {
                    $thumbWork = sys_get_temp_dir() . '/thumb-' . $name;
                    self::saveImage($thumb, $thumbWork, $extension);
                }
            } catch (\Throwable $e) {
                Logger::error('Thumbnail failed: ' . $e->getMessage());
            }
        }
        try {
            $storage->put(\App\Services\Storage\StorageDriver::PUBLIC, $name, $work, $mime);
            if ($thumbWork !== null && is_file($thumbWork)) {
                $storage->put(\App\Services\Storage\StorageDriver::PUBLIC, 'thumb-' . $name, $thumbWork, $mime);
                $result['thumb_path'] = 'thumb-' . $name;
            }
        } catch (\Throwable $e) {
            Logger::error('Image storage failed: ' . $e->getMessage());
            throw new DomainException('The image could not be saved. Please try again in a moment.');
        } finally {
            @unlink($work);
            if ($thumbWork !== null) {
                @unlink($thumbWork);
            }
        }
        return $result;
    }

    private static function resized(string $path, string $extension, int $width)
    {
        $image = match ($extension) {
            'jpg' => @imagecreatefromjpeg($path),
            'png' => @imagecreatefrompng($path),
            'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };
        if ($image === false) {
            return null;
        }
        $oldWidth = imagesx($image);
        $oldHeight = imagesy($image);
        if ($oldWidth <= $width) {
            return $image;
        }
        $newHeight = (int) round($oldHeight * $width / $oldWidth);
        $thumb = imagecreatetruecolor($width, $newHeight);
        imagecopyresampled($thumb, $image, 0, 0, 0, 0, $width, $newHeight, $oldWidth, $oldHeight);
        return $thumb;
    }

    private static function saveImage($image, string $path, string $extension): void
    {
        match ($extension) {
            'jpg' => imagejpeg($image, $path, 85),
            'png' => imagepng($image, $path, 6),
            'webp' => function_exists('imagewebp') ? imagewebp($image, $path, 85) : true,
            default => true,
        };
    }

    private static function itemSnapshot(?array $item): ?array
    {
        return $item === null ? null : [
            'name' => $item['name'], 'price_paisa' => (int) $item['price_paisa'],
            'category_id' => (int) $item['category_id'], 'fulfilment_source' => $item['fulfilment_source'],
            'availability' => $item['availability'], 'is_active' => (int) $item['is_active'],
        ];
    }
}
