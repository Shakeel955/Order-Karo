<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\InsightService;
use App\Services\NotificationService;
use App\Services\PurchasingService;

/** Insights and fraud flags (P5-INS). Flags wait for Admin review; nothing blocks automatically. */
final class InsightsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $flagStatus = (string) $request->query('flag_status', 'new');
        if (!in_array($flagStatus, ['new', 'reviewed', 'dismissed', 'all'], true)) {
            $flagStatus = 'new';
        }
        return $this->view('admin/insights/index', [
            'activeNav' => 'insights',
            'title' => 'Insights',
            'suggestions' => InsightService::reorderSuggestions(),
            'forecast' => InsightService::peakHourForecast(),
            'slowMoving' => InsightService::slowMoving(),
            'flags' => InsightService::flags($flagStatus),
            'flagStatus' => $flagStatus,
            'suppliers' => PurchasingService::suppliers(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function draftPo(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $po = InsightService::draftPoFromSuggestion(
            (int) $request->input('supplier_id', 0),
            (int) $request->input('stock_item_id', 0),
            $admin
        );
        return $this->redirect(
            '/admin/purchasing/purchase-orders/' . (int) $po['id'],
            'Draft purchase order ' . $po['number'] . ' created from the reorder suggestion.'
        );
    }

    public function reviewFlag(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $flag = InsightService::reviewFlag(
            (int) $id,
            (string) $request->input('status', ''),
            trim((string) $request->input('note', '')) ?: null,
            $admin
        );
        return $this->redirect('/admin/insights', 'Fraud flag marked ' . $flag['status'] . '.');
    }

    public function scanFraud(Request $request): Response
    {
        Auth::require(['admin']);
        $raised = InsightService::scanFraud();
        return $this->redirect(
            '/admin/insights',
            $raised === 0 ? 'Fraud scan complete. No new flags.' : 'Fraud scan complete. ' . $raised . ' new flag' . ($raised === 1 ? '' : 's') . ' raised.'
        );
    }
}
