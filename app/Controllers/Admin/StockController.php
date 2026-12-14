<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DomainException;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Services\MenuService;
use App\Services\NotificationService;
use App\Services\PurchasingService;
use App\Services\StockService;

/** Admin stock: items, ledger adjustments, recipes, batches and CSV (P2-STK, P4-EXPY). */
final class StockController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $menuItems = MenuService::itemsForAdmin(null, true);
        $recipes = [];
        foreach ($menuItems as $item) {
            $recipes[(int) $item['id']] = StockService::recipeFor((int) $item['id']);
        }
        $groups = MenuService::optionGroups(true);
        $optionIngredients = [];
        foreach ($groups as $group) {
            foreach ($group['options'] as $option) {
                $optionIngredients[(int) $option['id']] = StockService::optionIngredients((int) $option['id']);
            }
        }
        return $this->view('admin/stock/index', [
            'activeNav' => 'stock',
            'title' => 'Stock',
            'items' => StockService::items(true),
            'movements' => StockService::movements(null, 100),
            'batches' => StockService::batches(),
            'menuItems' => $menuItems,
            'recipes' => $recipes,
            'groups' => $groups,
            'optionIngredients' => $optionIngredients,
            'suppliers' => PurchasingService::suppliers(),
            'units' => StockService::UNITS,
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function store(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        StockService::saveItem($this->itemInput($request), null, $admin);
        return $this->redirect('/admin/stock', 'The stock item was added.');
    }

    public function update(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        StockService::saveItem($this->itemInput($request), (int) $id, $admin);
        return $this->redirect('/admin/stock', 'The stock item was saved.');
    }

    public function active(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $item = StockService::item((int) $id);
        if ($item === null) {
            $this->notFound('That stock item does not exist.');
        }
        $active = $request->input('is_active') === null
            ? !(int) $item['is_active']
            : filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN);
        StockService::setItemActive((int) $id, $active, $admin);
        return $this->redirect('/admin/stock', $active ? 'The stock item was restored.' : 'The stock item was deactivated.');
    }

    public function delete(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        StockService::deleteItem((int) $id, $admin);
        return $this->redirect('/admin/stock', 'The stock item was deleted.');
    }

    public function adjust(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $quantity = $request->input('quantity');
        if (!is_numeric($quantity)) {
            throw new DomainException('Enter an adjustment quantity, for example 2 or -0.5.');
        }
        StockService::adjust((int) $id, (float) $quantity, (string) $request->input('reason', ''), $admin);
        return $this->redirect('/admin/stock', 'Stock adjusted. The movement is in the ledger below.');
    }

    public function recipe(Request $request, string $menuItemId): Response
    {
        $admin = Auth::require(['admin']);
        StockService::saveRecipe((int) $menuItemId, self::cleanIngredients($request->input('ingredients', [])), $admin);
        return $this->redirect('/admin/stock#recipe-' . (int) $menuItemId, 'The recipe was saved.');
    }

    public function optionIngredients(Request $request, string $optionId): Response
    {
        $admin = Auth::require(['admin']);
        StockService::saveOptionIngredients((int) $optionId, self::cleanIngredients($request->input('ingredients', [])), $admin);
        return $this->redirect('/admin/stock#option-' . (int) $optionId, 'The option ingredients were saved.');
    }

    public function receiveBatch(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $quantity = $request->input('quantity');
        if (!is_numeric($quantity)) {
            throw new DomainException('Enter the received quantity.');
        }
        $supplierId = (int) $request->input('supplier_id', 0);
        StockService::receiveBatch(
            (int) $id,
            (float) $quantity,
            (string) $request->input('batch_number', ''),
            trim((string) $request->input('expiry_date', '')) ?: null,
            Money::toPaisa((string) $request->input('unit_cost', '0')),
            $supplierId > 0 ? $supplierId : null,
            $admin
        );
        return $this->redirect('/admin/stock', 'The batch was received into stock.');
    }

    public function writeOffBatch(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        StockService::writeOffExpiredBatch((int) $id, $admin);
        return $this->back($request, '/admin/stock', 'The batch was written off as expired wastage.');
    }

    public function export(Request $request): Response
    {
        Auth::require(['admin']);
        return new Response(StockService::exportCsv(), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="stock-' . gmdate('Ymd-His') . '.csv"',
        ]);
    }

    public function import(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $csv = trim((string) $request->input('csv_text', ''));
        $file = $request->file('csv_file');
        if ($file !== null) {
            if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
                throw new DomainException('The CSV file could not be uploaded.');
            }
            $csv = (string) file_get_contents((string) $file['tmp_name']);
        }
        if (trim($csv) === '') {
            throw new DomainException('Choose a CSV file or paste CSV text to import.');
        }
        [$created, $errors] = StockService::importCsv($csv, $admin);
        $message = $created . ' stock item' . ($created === 1 ? '' : 's') . ' imported.';
        if ($errors !== []) {
            $message .= ' Skipped: ' . implode(' ', array_slice($errors, 0, 5))
                . (count($errors) > 5 ? ' And ' . (count($errors) - 5) . ' more.' : '');
        }
        return $this->redirect('/admin/stock', $message, $errors === [] ? 'success' : 'info');
    }

    private function itemInput(Request $request): array
    {
        return $request->only(['name', 'unit', 'low_threshold', 'is_perishable', 'opening_quantity']);
    }

    /** Blank or zero rows mean "not an ingredient"; the service rejects zero quantities. */
    private static function cleanIngredients(mixed $ingredients): array
    {
        $clean = [];
        foreach ((array) $ingredients as $stockId => $quantity) {
            if ($quantity === '' || $quantity === null || !is_numeric($quantity) || (float) $quantity == 0.0) {
                continue;
            }
            $clean[(int) $stockId] = $quantity;
        }
        return $clean;
    }
}
