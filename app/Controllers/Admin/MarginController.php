<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\MarginService;
use App\Services\NotificationService;

/** Dish food cost, margin and ingredient price history. */
final class MarginController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/margins/index', [
            'activeNav' => 'margins',
            'title' => 'Food cost and margins',
            'dishes' => MarginService::dishMargins(),
            'history' => MarginService::priceHistory(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }
}
