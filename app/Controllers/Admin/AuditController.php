<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;

/** Audit log page (P1-AUD-03): filter by user, date range, action and record; paged. */
final class AuditController extends Controller
{
    private const PAGE_SIZE = 50;

    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $filters = [
            'user' => trim((string) $request->query('user', '')),
            'from' => trim((string) $request->query('from', '')),
            'to' => trim((string) $request->query('to', '')),
            'action' => trim((string) $request->query('action', '')),
            'record_type' => trim((string) $request->query('record_type', '')),
            'record_id' => trim((string) $request->query('record_id', '')),
        ];
        $page = max(1, (int) $request->query('page', 1));
        $where = ['1 = 1'];
        $params = [];
        if ($filters['user'] !== '') {
            $where[] = '(actor_name LIKE ? OR actor_user_id = ?)';
            array_push($params, '%' . $filters['user'] . '%', is_numeric($filters['user']) ? (int) $filters['user'] : -1);
        }
        if ($filters['from'] !== '') {
            [$start] = Clock::dayRange($filters['from']);
            $where[] = 'created_at >= ?';
            $params[] = $start;
        }
        if ($filters['to'] !== '') {
            [, $end] = Clock::dayRange($filters['to']);
            $where[] = 'created_at < ?';
            $params[] = $end;
        }
        if ($filters['action'] !== '') {
            $where[] = 'action LIKE ?';
            $params[] = '%' . $filters['action'] . '%';
        }
        if ($filters['record_type'] !== '') {
            $where[] = 'record_type = ?';
            $params[] = $filters['record_type'];
        }
        if ($filters['record_id'] !== '') {
            $where[] = 'record_id = ?';
            $params[] = $filters['record_id'];
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) Database::value("SELECT COUNT(*) FROM audit_log WHERE $whereSql", $params);
        $entries = Database::fetchAll(
            "SELECT * FROM audit_log WHERE $whereSql ORDER BY id DESC LIMIT " . self::PAGE_SIZE
            . ' OFFSET ' . (($page - 1) * self::PAGE_SIZE),
            $params
        );
        return $this->view('admin/audit', [
            'activeNav' => 'audit',
            'title' => 'Audit and security',
            'entries' => $entries,
            'filters' => $filters,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PAGE_SIZE)),
            'total' => $total,
            'actions' => Database::column('SELECT DISTINCT action FROM audit_log ORDER BY action'),
            'recordTypes' => Database::column('SELECT DISTINCT record_type FROM audit_log WHERE record_type IS NOT NULL ORDER BY record_type'),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }
}
