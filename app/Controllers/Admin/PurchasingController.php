<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DomainException;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;
use App\Services\PurchasingService;
use App\Services\StockService;

/** Suppliers, purchase orders, goods received, wastage review and expiry (P4-SUP, P4-WST, P4-EXPY). */
final class PurchasingController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $status = trim((string) $request->query('status', ''));
        $from = trim((string) $request->query('from', '')) ?: null;
        $to = trim((string) $request->query('to', '')) ?: null;
        return $this->view('admin/purchasing/index', [
            'activeNav' => 'purchasing',
            'title' => 'Purchasing',
            'status' => $status,
            'from' => $from,
            'to' => $to,
            'suppliers' => PurchasingService::suppliers(true),
            'purchaseOrders' => PurchasingService::purchaseOrders($status !== '' ? $status : null),
            'wastage' => PurchasingService::wastageList(),
            'wastageReport' => PurchasingService::wastageReport($from, $to),
            'batches' => StockService::batches(),
            'stockItems' => StockService::items(true),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    // ---------- Suppliers ----------

    public function storeSupplier(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        PurchasingService::saveSupplier($this->supplierInput($request), $this->stockItemIds($request), null, $admin);
        return $this->redirect('/admin/purchasing', 'The supplier was added.');
    }

    public function updateSupplier(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        PurchasingService::saveSupplier($this->supplierInput($request), $this->stockItemIds($request), (int) $id, $admin);
        return $this->redirect('/admin/purchasing', 'The supplier was saved.');
    }

    public function supplierActive(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $active = $this->activeInput($request, PurchasingService::suppliers(true), (int) $id);
        PurchasingService::setSupplierActive((int) $id, $active, $admin);
        return $this->redirect('/admin/purchasing', $active ? 'The supplier was restored.' : 'The supplier was deactivated.');
    }

    public function deleteSupplier(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        PurchasingService::deleteSupplier((int) $id, $admin);
        return $this->redirect('/admin/purchasing', 'The supplier was deleted.');
    }

    private function supplierInput(Request $request): array
    {
        return [
            'name' => (string) $request->input('name', ''),
            'contact' => (string) $request->input('contact', ''),
            'payment_terms' => (string) $request->input('payment_terms', ''),
            'is_active' => $request->input('is_active', 1),
        ];
    }

    private function stockItemIds(Request $request): array
    {
        return array_map('intval', (array) $request->input('stock_item_ids', []));
    }

    // ---------- Purchase orders ----------

    public function storePurchaseOrder(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $po = PurchasingService::createPurchaseOrder(
            (int) $request->input('supplier_id', 0),
            $this->poLines($request),
            trim((string) $request->input('note', '')) ?: null,
            $admin
        );
        return $this->redirect(
            '/admin/purchasing/purchase-orders/' . (int) $po['id'],
            'Draft purchase order ' . $po['number'] . ' created.'
        );
    }

    public function draftFromLowStock(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $po = PurchasingService::draftFromLowStock((int) $request->input('supplier_id', 0), $admin);
        return $this->redirect(
            '/admin/purchasing/purchase-orders/' . (int) $po['id'],
            'Draft purchase order ' . $po['number'] . ' created from the low-stock list.'
        );
    }

    public function purchaseOrder(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $po = PurchasingService::purchaseOrder((int) $id);
        if ($po === null) {
            $this->notFound('That purchase order does not exist.');
        }
        return $this->view('admin/purchasing/purchase-order', [
            'activeNav' => 'purchasing',
            'title' => 'Purchase order ' . $po['number'],
            'po' => $po,
            'stockItems' => StockService::items(true),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function updatePurchaseOrder(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $po = PurchasingService::updateDraft(
            (int) $id,
            $this->poLines($request),
            trim((string) $request->input('note', '')) ?: null,
            $admin
        );
        return $this->redirect('/admin/purchasing/purchase-orders/' . (int) $po['id'], 'The draft purchase order was saved.');
    }

    public function purchaseOrderStatus(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $po = PurchasingService::setStatus((int) $id, (string) $request->input('status', ''), $admin);
        return $this->redirect(
            '/admin/purchasing/purchase-orders/' . (int) $po['id'],
            'Purchase order ' . $po['number'] . ' is now ' . status_label($po['status']) . '.'
        );
    }

    public function receive(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $quantity = $request->input('quantity');
        if (!is_numeric($quantity)) {
            throw new DomainException('Enter the received quantity.');
        }
        PurchasingService::receive(
            (int) $id,
            (float) $quantity,
            (string) $request->input('batch_number', ''),
            trim((string) $request->input('expiry_date', '')) ?: null,
            Money::toPaisa((string) $request->input('unit_cost', '0')),
            $admin
        );
        return $this->back($request, '/admin/purchasing', 'Goods received into stock.');
    }

    /** Checkbox lines: stock_item_ids[] with quantity[id] and expected_cost[id] in rupees. */
    private function poLines(Request $request): array
    {
        $quantities = (array) $request->input('quantity', []);
        $costs = (array) $request->input('expected_cost', []);
        $lines = [];
        foreach ((array) $request->input('stock_item_ids', []) as $stockId) {
            $stockId = (int) $stockId;
            $lines[] = [
                'stock_item_id' => $stockId,
                'quantity' => $quantities[$stockId] ?? $quantities[(string) $stockId] ?? 0,
                'expected_unit_cost_paisa' => Money::toPaisa((string) ($costs[$stockId] ?? $costs[(string) $stockId] ?? '0')),
            ];
        }
        return $lines;
    }

    // ---------- Wastage review ----------

    public function reviewWastage(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        PurchasingService::reviewWastage((int) $id, $admin, trim((string) $request->input('comment', '')) ?: null);
        return $this->redirect('/admin/purchasing', 'The wastage entry was reviewed. The original entry is unchanged.');
    }

    private function activeInput(Request $request, array $rows, int $id): bool
    {
        if ($request->input('is_active') !== null) {
            return filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN);
        }
        foreach ($rows as $row) {
            if ((int) $row['id'] === $id) {
                return !(int) $row['is_active'];
            }
        }
        return true;
    }
}
