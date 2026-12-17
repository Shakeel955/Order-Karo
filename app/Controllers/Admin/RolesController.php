<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\AuditLog;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;
use App\Services\PermissionService;

/** Custom roles: a built-in role with some features switched off. */
final class RolesController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/roles/index', [
            'activeNav' => 'roles', 'title' => 'Custom roles', 'roles' => PermissionService::all(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function store(Request $request): Response
    {
        Auth::require(['admin']);
        $id = PermissionService::save(null, (string) $request->input('name', ''), (string) $request->input('base_role', ''), (array) $request->input('features', []));
        AuditLog::record('custom_role_saved', 'custom_role', $id, null, ['name' => $request->input('name')]);
        return $this->redirect('/admin/roles', 'The role was created.');
    }

    public function update(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        PermissionService::save((int) $id, (string) $request->input('name', ''), (string) $request->input('base_role', ''), (array) $request->input('features', []));
        AuditLog::record('custom_role_saved', 'custom_role', (int) $id, null, ['name' => $request->input('name')]);
        return $this->redirect('/admin/roles', 'The role was saved.');
    }

    public function delete(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        PermissionService::delete((int) $id);
        AuditLog::record('custom_role_deleted', 'custom_role', (int) $id);
        return $this->redirect('/admin/roles', 'The role was deleted. People who had it now have the full built-in role.');
    }
}
