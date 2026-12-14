<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;

/** Admin notification centre: every admin type, with links and unread state. */
final class NotificationsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $unreadOnly = (bool) $request->query('unread');
        $type = trim((string) $request->query('type', ''));
        $all = NotificationService::listForAdmin($unreadOnly, 200);
        $types = array_values(array_unique(array_map(fn (array $n) => (string) $n['type'], $all)));
        sort($types);
        $notifications = $type === '' ? $all
            : array_values(array_filter($all, fn (array $n) => $n['type'] === $type));
        return $this->view('admin/notifications', [
            'activeNav' => 'notifications',
            'title' => 'Notifications',
            'notifications' => $notifications,
            'types' => $types,
            'type' => $type,
            'unreadOnly' => $unreadOnly,
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function read(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        NotificationService::markRead((int) $id, $admin);
        return $this->back($request, '/admin/notifications');
    }

    public function readAll(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $count = NotificationService::markAllRead($admin);
        return $this->redirect('/admin/notifications', $count . ' notification' . ($count === 1 ? '' : 's') . ' marked as read.');
    }

    public function unreadCount(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->json(['unread' => NotificationService::unreadCount()]);
    }
}
