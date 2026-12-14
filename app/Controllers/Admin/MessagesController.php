<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\CommunicationService;
use App\Services\NotificationService;

/** Admin messages (COM-06/07): search everything, send to a screen, see presence. */
final class MessagesController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $filters = [
            'author' => trim((string) $request->query('author', '')),
            'date' => trim((string) $request->query('date', '')),
            'order' => trim((string) $request->query('order', '')),
        ];
        $results = CommunicationService::adminSearch($filters);
        return $this->view('admin/messages', [
            'activeNav' => 'messages',
            'title' => 'Messages',
            'filters' => $filters,
            'messages' => $results['messages'],
            'handovers' => $results['handovers'],
            'reports' => $results['reports'],
            'notes' => $results['notes'],
            'presence' => CommunicationService::presence(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function send(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        CommunicationService::sendMessage($admin, (string) $request->input('to_screen', ''), (string) $request->input('body', ''));
        return $this->redirect('/admin/messages', 'Message sent. It shows as a banner until it is read.');
    }

    public function handover(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        CommunicationService::addHandover($admin, (string) $request->input('audience', 'all_staff'), (string) $request->input('body', ''));
        return $this->redirect('/admin/messages', 'Handover note saved. Staff must acknowledge it.');
    }

    public function presenceData(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->json(['presence' => CommunicationService::presence()]);
    }
}
