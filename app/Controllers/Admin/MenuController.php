<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\MenuService;
use App\Services\StockService;

/**
 * Menu and master data (ADM-01 to 10, MENU): items, categories, option groups, tags.
 * The screen has tabs for each record type, mirroring the mockup.
 */
final class MenuController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $tab = (string) $request->query('tab', 'items');
        $q = (string) $request->query('q', '');
        $categoryId = $request->query('category');
        $data = [
            'activeNav' => 'menu',
            'title' => 'Menu and master data',
            'tab' => $tab,
            'q' => $q,
            'categories' => MenuService::categories(true),
            'groups' => MenuService::optionGroups(true),
            'tags' => MenuService::tags(),
            'deactivated' => ['items' => [], 'categories' => [], 'groups' => []],
        ];

        $includeInactive = $tab === 'deactivated';
        $data['items'] = self::searchItems($q, $categoryId !== null && $categoryId !== '' ? (int) $categoryId : null, $includeInactive);
        if ($tab === 'deactivated') {
            $data['deactivated'] = [
                'items' => array_values(array_filter(self::searchItems($q, null, true), fn (array $i) => !(int) $i['is_active'])),
                'categories' => \App\Core\Database::fetchAll("SELECT c.*, (SELECT COUNT(*) FROM menu_items mi WHERE mi.category_id = c.id) AS item_count FROM menu_categories c WHERE c.is_active = FALSE ORDER BY c.name"),
                'groups' => \App\Core\Database::fetchAll("SELECT g.*, (SELECT COUNT(*) FROM menu_item_option_groups miog WHERE miog.group_id = g.id) AS item_count FROM option_groups g WHERE g.is_active = FALSE ORDER BY g.name"),
            ];
        }
        $editGroupId = (int) $request->query('edit', 0);
        $data['editGroup'] = null;
        if ($tab === 'groups' && $editGroupId > 0) {
            foreach ($data['groups'] as $group) {
                if ((int) $group['id'] === $editGroupId) {
                    $data['editGroup'] = $group;
                }
            }
        }
        return $this->view('admin/menu/index', $data);
    }

    private static function searchItems(string $q, ?int $categoryId, bool $includeInactive): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($q !== '') {
            $where[] = '(mi.name LIKE ? OR mi.barcode LIKE ?)';
            array_push($params, "%$q%", "%$q%");
        }
        if ($categoryId !== null) {
            $where[] = 'mi.category_id = ?';
            $params[] = $categoryId;
        }
        if (!$includeInactive) {
            $where[] = 'mi.is_active = TRUE';
        }
        return \App\Core\Database::fetchAll(
            'SELECT mi.*, c.name AS category_name FROM menu_items mi JOIN menu_categories c ON c.id = mi.category_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY c.sort_order, mi.sort_order, mi.name',
            $params
        );
    }

    // ---------- Items ----------

    public function createItem(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/menu/item-form', $this->formData(null));
    }

    public function editItem(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $item = \App\Core\Database::fetch('SELECT * FROM menu_items WHERE id = ?', [(int) $id]);
        if ($item === null) {
            $this->notFound('No such menu item.');
        }
        return $this->view('admin/menu/item-form', $this->formData($item));
    }

    private function formData(?array $item): array
    {
        $tags = [];
        $groups = [];
        if ($item !== null) {
            $tags = \App\Core\Database::column('SELECT tag_id FROM menu_item_tags WHERE item_id = ?', [(int) $item['id']]);
            $groups = \App\Core\Database::column('SELECT group_id FROM menu_item_option_groups WHERE item_id = ?', [(int) $item['id']]);
        }
        return [
            'activeNav' => 'menu',
            'title' => $item === null ? 'Add item' : 'Edit item',
            'item' => $item,
            'itemTags' => array_map('intval', $tags),
            'itemGroups' => array_map('intval', $groups),
            'categories' => MenuService::categories(),
            'groups' => MenuService::optionGroups(),
            'tags' => MenuService::tags(),
            'stockItems' => StockService::items(true),
        ];
    }

    public function storeItem(Request $request): Response
    {
        Auth::require(['admin']);
        // Validate/store the image first: a bad image must not leave an item behind.
        $paths = $this->storeUploadedImage($request);
        try {
            $id = MenuService::saveItem($this->itemInput($request), null);
        } catch (\Throwable $e) {
            $this->deleteImageFiles($paths);
            throw $e;
        }
        $this->attachImage($id, $paths);
        return $this->redirect('/admin/menu', 'The item was added.');
    }

    public function updateItem(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $paths = $this->storeUploadedImage($request);
        try {
            MenuService::saveItem($this->itemInput($request), (int) $id);
        } catch (\Throwable $e) {
            $this->deleteImageFiles($paths);
            throw $e;
        }
        $this->attachImage((int) $id, $paths);
        return $this->redirect('/admin/menu', 'The item was saved. New orders use the new details; past orders keep their copies.');
    }

    private function itemInput(Request $request): array
    {
        return $request->only(['name', 'name_ur', 'description', 'description_ur', 'price', 'category_id', 'fulfilment_source', 'availability', 'is_counter_shelf', 'barcode', 'stock_item_id', 'option_group_ids', 'tag_ids']);
    }

    private function storeUploadedImage(Request $request): ?array
    {
        $file = $request->file('image');
        return $file === null ? null : MenuService::storeImage($file);
    }

    private function attachImage(int $itemId, ?array $paths): void
    {
        if ($paths === null) {
            return;
        }
        $old = \App\Core\Database::fetch('SELECT image_path, thumb_path FROM menu_items WHERE id = ?', [$itemId]);
        \App\Core\Database::update('menu_items', ['image_path' => $paths['image_path'], 'thumb_path' => $paths['thumb_path'], 'updated_at' => now_utc()], ['id' => $itemId]);
        if ($old !== null) {
            $this->deleteImageFiles(['image_path' => $old['image_path'], 'thumb_path' => $old['thumb_path']]);
        }
    }

    private function deleteImageFiles(?array $paths): void
    {
        if ($paths === null) {
            return;
        }
        $storage = \App\Services\Storage\Storage::driver();
        foreach (['image_path', 'thumb_path'] as $key) {
            if (!empty($paths[$key]) && !str_starts_with((string) $paths[$key], 'assets/')) {
                try {
                    $storage->delete(\App\Services\Storage\StorageDriver::PUBLIC, basename((string) $paths[$key]));
                } catch (\Throwable) {
                    // an orphaned old file is harmless; the new image is already saved
                }
            }
        }
    }

    public function duplicateItem(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $newId = MenuService::duplicateItem((int) $id);
        return $this->redirect('/admin/menu/items/' . $newId, 'A copy was created. Edit the price and availability before saving.');
    }

    public function deactivateItem(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::setItemActive((int) $id, false);
        return $this->redirect('/admin/menu', 'The item was deactivated. It is hidden from every menu; past orders keep their copies.');
    }

    public function restoreItem(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::setItemActive((int) $id, true);
        return $this->redirect('/admin/menu?tab=deactivated', 'The item was restored.');
    }

    public function deleteItem(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::deleteItem((int) $id);
        return $this->redirect('/admin/menu', 'The item was deleted. The full old record is in the audit log.');
    }

    public function toggleSoldOut(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $item = \App\Core\Database::fetch('SELECT manual_sold_out FROM menu_items WHERE id = ?', [(int) $id]);
        MenuService::setItemSoldOut((int) $id, !(int) ($item['manual_sold_out'] ?? 0));
        return $this->redirect('/admin/menu', $item['manual_sold_out'] ? 'The item is available again.' : 'The item is marked sold out.');
    }

    // ---------- CSV import/export (ADM-04) ----------

    public function importForm(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/menu/import', ['activeNav' => 'menu', 'title' => 'Import menu items']);
    }

    public function importPreview(Request $request): Response
    {
        Auth::require(['admin']);
        $rows = self::parseCsv($request);
        Session::put('menu_import_preview', $rows);
        return $this->view('admin/menu/import', ['activeNav' => 'menu', 'title' => 'Import menu items', 'preview' => $rows, 'validCount' => count(array_filter($rows, fn (array $r) => $r['valid']))]);
    }

    public function import(Request $request): Response
    {
        Auth::require(['admin']);
        $rows = Session::get('menu_import_preview');
        Session::forget('menu_import_preview');
        if (!is_array($rows)) {
            $rows = self::parseCsv($request);
        }
        $created = 0;
        $skipped = [];
        foreach ($rows as $row) {
            if (!$row['valid']) {
                $skipped[] = $row;
                continue;
            }
            try {
                MenuService::saveItem([
                    'name' => $row['name'], 'description' => $row['description'], 'price' => $row['price'],
                    'category_id' => $row['category_id'], 'fulfilment_source' => $row['source'],
                    'availability' => $row['availability'], 'is_counter_shelf' => $row['shelf'],
                ], null);
                $created++;
            } catch (\Throwable $e) {
                $skipped[] = $row + ['reason' => $e->getMessage()];
            }
        }
        \App\Core\AuditLog::record('menu_imported', 'menu_item', null, null, ['created' => $created, 'skipped' => count($skipped)]);
        return $this->view('admin/menu/import', ['activeNav' => 'menu', 'title' => 'Import menu items', 'result' => ['created' => $created, 'skipped' => $skipped]]);
    }

    private static function parseCsv(Request $request): array
    {
        $file = $request->file('csv');
        if ($file === null) {
            throw new \App\Core\ValidationException(['csv' => 'Choose a CSV file to upload.'], []);
        }
        $content = str_replace("\xef\xbb\xbf", '', (string) file_get_contents((string) $file['tmp_name']));
        $lines = array_filter(array_map('trim', explode("\n", $content)), fn (string $l) => $l !== '');
        $categories = [];
        foreach (MenuService::categories(true) as $category) {
            $categories[mb_strtolower($category['name'])] = (int) $category['id'];
        }
        $rows = [];
        foreach ($lines as $index => $line) {
            if ($index === 0 && stripos($line, 'name') !== false) {
                continue;
            }
            $parts = array_map('trim', str_getcsv($line));
            [$name, $categoryName, $price, $source, $description, $shelf] = array_pad($parts, 6, '');
            $categoryId = $categories[mb_strtolower($categoryName)] ?? null;
            $reason = null;
            if ($name === '' || mb_strlen($name) > 100) {
                $reason = 'Name is required (up to 100 characters).';
            } elseif ($categoryId === null) {
                $reason = "Category \"$categoryName\" does not exist. Create it first.";
            } elseif (!is_numeric(str_replace(',', '', $price)) || (float) str_replace(',', '', $price) <= 0) {
                $reason = 'Price must be a number above zero.';
            } elseif (!in_array($source, ['kitchen', 'inventory'], true)) {
                $reason = 'Source must be kitchen or inventory.';
            }
            $rows[] = [
                'name' => $name, 'category' => $categoryName, 'price' => str_replace(',', '', $price),
                'source' => $source ?: 'kitchen', 'description' => $description, 'shelf' => in_array(strtolower($shelf), ['yes', '1', 'true'], true),
                'availability' => strtolower($shelf) === 'counter only' ? 'counter_only' : 'app_and_counter',
                'category_id' => $categoryId, 'valid' => $reason === null, 'reason' => $reason,
            ];
        }
        return $rows;
    }

    public function export(Request $request): Response
    {
        Auth::require(['admin']);
        $items = self::searchItems('', null, true);
        $lines = ['name,category,price,source,description,shelf'];
        foreach ($items as $item) {
            $lines[] = implode(',', [
                self::csvCell($item['name']), self::csvCell($item['category_name']),
                \App\Core\Money::toInput((int) $item['price_paisa']), $item['fulfilment_source'],
                self::csvCell((string) ($item['description'] ?? '')),
                (int) $item['is_counter_shelf'] ? 'yes' : 'no',
            ]);
        }
        return new \App\Core\Response(implode("\n", $lines) . "\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="menu-' . gmdate('Ymd-His') . '.csv"',
        ]);
    }

    private static function csvCell(string $value): string
    {
        return str_contains($value, ',') || str_contains($value, '"') ? '"' . str_replace('"', '""', $value) . '"' : $value;
    }

    // ---------- Categories ----------

    public function storeCategory(Request $request): Response
    {
        Auth::require(['admin']);
        MenuService::saveCategory($request->only(['name', 'name_ur']));
        return $this->redirect('/admin/menu?tab=categories', 'The category was added.');
    }

    public function updateCategory(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::saveCategory($request->only(['name', 'name_ur']), (int) $id);
        return $this->redirect('/admin/menu?tab=categories', 'The category was saved.');
    }

    public function deleteCategory(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::deleteCategory((int) $id);
        return $this->redirect('/admin/menu?tab=categories', 'The category was deleted.');
    }

    public function deactivateCategory(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::setCategoryActive((int) $id, false);
        return $this->redirect('/admin/menu?tab=categories', 'The category was deactivated.');
    }

    public function restoreCategory(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::setCategoryActive((int) $id, true);
        return $this->redirect('/admin/menu?tab=deactivated', 'The category was restored.');
    }

    public function hideCategory(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::setCategoryHidden((int) $id, true);
        return $this->redirect('/admin/menu?tab=categories', 'The category is hidden from the customer menu.');
    }

    public function showCategory(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::setCategoryHidden((int) $id, false);
        return $this->redirect('/admin/menu?tab=categories', 'The category is visible again.');
    }

    // ---------- Option groups and options ----------

    public function storeGroup(Request $request): Response
    {
        Auth::require(['admin']);
        $groupId = MenuService::saveGroup($request->only(['name', 'name_ur', 'selection', 'is_required']));
        foreach ((array) $request->input('options', []) as $option) {
            if (is_array($option) && trim((string) ($option['name'] ?? '')) !== '') {
                MenuService::saveOption(['name' => $option['name'], 'name_ur' => $option['name_ur'] ?? '', 'price_add_on' => $option['price_add_on'] ?? '0'], $groupId);
            }
        }
        return $this->redirect('/admin/menu?tab=groups', 'The option group was added.');
    }

    public function updateGroup(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::saveGroup($request->only(['name', 'name_ur', 'selection', 'is_required']), (int) $id);
        $existing = \App\Core\Database::column('SELECT id FROM options WHERE group_id = ?', [(int) $id]);
        $kept = [];
        foreach ((array) $request->input('options', []) as $option) {
            if (!is_array($option) || trim((string) ($option['name'] ?? '')) === '') {
                continue;
            }
            $optionId = isset($option['id']) && (int) $option['id'] > 0 ? (int) $option['id'] : null;
            $savedId = MenuService::saveOption(['name' => $option['name'], 'name_ur' => $option['name_ur'] ?? '', 'price_add_on' => $option['price_add_on'] ?? '0'], (int) $id, $optionId);
            $kept[] = $savedId;
        }
        foreach (array_diff($existing, $kept) as $removedId) {
            MenuService::deleteOption((int) $removedId);
        }
        return $this->redirect('/admin/menu?tab=groups', 'The option group was saved.');
    }

    public function deleteGroup(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::deleteGroup((int) $id);
        return $this->redirect('/admin/menu?tab=groups', 'The option group was deleted.');
    }

    public function deactivateGroup(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::setGroupActive((int) $id, false);
        return $this->redirect('/admin/menu?tab=groups', 'The option group was deactivated.');
    }

    public function restoreGroup(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::setGroupActive((int) $id, true);
        return $this->redirect('/admin/menu?tab=deactivated', 'The option group was restored.');
    }

    // ---------- Tags ----------

    public function storeTag(Request $request): Response
    {
        Auth::require(['admin']);
        MenuService::saveTag($request->only(['name', 'name_ur']));
        return $this->redirect('/admin/menu?tab=tags', 'The tag was added.');
    }

    public function updateTag(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::saveTag($request->only(['name', 'name_ur']), (int) $id);
        return $this->redirect('/admin/menu?tab=tags', 'The tag was saved.');
    }

    public function deleteTag(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        MenuService::deleteTag((int) $id);
        return $this->redirect('/admin/menu?tab=tags', 'The tag was deleted.');
    }

    /** Drag-and-drop or button reorder for categories and items (ADM-03). */
    public function reorder(Request $request): Response
    {
        Auth::require(['admin']);
        $type = (string) $request->input('type', 'item');
        MenuService::reorder($type, (array) $request->input('ids', []));
        return $this->json(['ok' => true]);
    }
}
