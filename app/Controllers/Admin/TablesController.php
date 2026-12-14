<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\TableService;

/** Tables and QR (P1-TBL-01, TBL-01 to 04): list, add, rename, deactivate, delete, areas. */
final class TablesController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/tables/index', [
            'activeNav' => 'tables',
            'title' => 'Tables',
            'tables' => TableService::tables(true),
            'areas' => TableService::areas(),
        ]);
    }

    /** Printable QR sheet for every table, deactivated ones marked (P2-QR-01). */
    public function qrSheet(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/tables/qr-sheet', [
            'activeNav' => 'qr_sheet',
            'title' => 'Table QR sheet',
            'tables' => TableService::tables(true),
            'areas' => TableService::areas(),
        ]);
    }

    public function store(Request $request): Response
    {
        Auth::require(['admin']);
        TableService::saveTable($request->only(['number', 'area_id']));
        return $this->redirect('/admin/tables', 'The table was added.');
    }

    public function update(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        TableService::saveTable($request->only(['number', 'area_id']), (int) $id);
        return $this->redirect('/admin/tables', 'The table was renamed. New orders use the new number; past orders keep the number they were placed with.');
    }

    public function deactivate(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        TableService::setTableActive((int) $id, false);
        return $this->redirect('/admin/tables', 'The table was deactivated. Its QR code now shows a clear message instead of the menu.');
    }

    public function reactivate(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        TableService::setTableActive((int) $id, true);
        return $this->redirect('/admin/tables', 'The table was reactivated.');
    }

    public function delete(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        TableService::deleteTable((int) $id);
        return $this->redirect('/admin/tables', 'The table was deleted.');
    }

    public function storeArea(Request $request): Response
    {
        Auth::require(['admin']);
        TableService::saveArea($request->only(['name']));
        return $this->redirect('/admin/tables', 'The area was added.');
    }

    public function updateArea(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        TableService::saveArea($request->only(['name']), (int) $id);
        return $this->redirect('/admin/tables', 'The area was renamed.');
    }

    public function deleteArea(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        TableService::deleteArea((int) $id);
        return $this->redirect('/admin/tables', 'The area was deleted.');
    }
}
