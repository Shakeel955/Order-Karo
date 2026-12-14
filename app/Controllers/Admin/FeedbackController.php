<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\FeedbackService;
use App\Services\NotificationService;

/** Customer feedback for Admin, with low ratings flagged (P3-FBK-03). */
final class FeedbackController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $flaggedOnly = (bool) $request->query('flagged');
        return $this->view('admin/feedback/index', [
            'activeNav' => 'feedback',
            'title' => 'Feedback',
            'flaggedOnly' => $flaggedOnly,
            'feedback' => FeedbackService::listForAdmin($flaggedOnly),
            'itemAverages' => FeedbackService::itemAverages(),
            'flaggedCount' => FeedbackService::flaggedCount(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }
}
