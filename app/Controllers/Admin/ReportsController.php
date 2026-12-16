<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Request;
use App\Core\Response;
use App\Services\ExportService;
use App\Services\NotificationService;
use App\Services\ReportService;

/** Reports with PDF/Excel/CSV export and weekly schedules (P3-RPT, ERP-04). */
final class ReportsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        [$from, $to] = $this->range($request);
        return $this->view('admin/reports/index', [
            'activeNav' => 'reports',
            'title' => 'Reports',
            'reports' => ReportService::REPORTS,
            'from' => $from,
            'to' => $to,
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function show(Request $request, string $report): Response
    {
        Auth::require(['admin']);
        if (!isset(ReportService::REPORTS[$report])) {
            $this->notFound('That report does not exist.');
        }
        [$from, $to] = $this->range($request);
        [$headers, $rows, $totals] = ReportService::data($report, $from, $to);
        return $this->view('admin/reports/show', [
            'activeNav' => 'reports',
            'title' => ReportService::REPORTS[$report],
            'report' => $report,
            'reportTitle' => ReportService::REPORTS[$report],
            'from' => $from,
            'to' => $to,
            'headers' => $headers,
            'rows' => $rows,
            'totals' => $totals,
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function export(Request $request, string $report): Response
    {
        Auth::require(['admin']);
        if (!isset(ReportService::REPORTS[$report])) {
            $this->notFound('That report does not exist.');
        }
        $format = strtolower((string) $request->query('format', 'csv'));
        if (!in_array($format, ['pdf', 'xlsx', 'csv'], true)) {
            $format = 'csv';
        }
        [$from, $to] = $this->range($request);
        [$headers, $rows, $totals] = ReportService::data($report, $from, $to);
        if ($totals !== null) {
            $rows[] = $totals;
        }
        $title = ReportService::REPORTS[$report];
        $bytes = match ($format) {
            'pdf' => ExportService::pdf($title, $headers, $rows, $from . ' to ' . $to),
            'xlsx' => ExportService::xlsx($title, $headers, $rows),
            default => ExportService::csv($headers, $rows),
        };
        $contentType = match ($format) {
            'pdf' => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'text/csv; charset=UTF-8',
        };
        return new Response($bytes, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $report . '-' . $from . '-to-' . $to . '.' . $format . '"',
        ]);
    }

    // ---------- Scheduled reports ----------

    public function schedules(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/reports/schedules', [
            'activeNav' => 'reports',
            'title' => 'Scheduled reports',
            'reports' => ReportService::REPORTS,
            'schedules' => ReportService::schedules(),
            'runs' => ReportService::reportRuns(50),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function storeSchedule(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        ReportService::saveSchedule($this->scheduleInput($request), null, $admin);
        return $this->redirect('/admin/reports/schedules', 'The report schedule was added.');
    }

    public function updateSchedule(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        ReportService::saveSchedule($this->scheduleInput($request), (int) $id, $admin);
        return $this->redirect('/admin/reports/schedules', 'The report schedule was saved.');
    }

    public function deleteSchedule(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        ReportService::deleteSchedule((int) $id, $admin);
        return $this->redirect('/admin/reports/schedules', 'The report schedule was deleted.');
    }

    /** Serves a generated report file by basename only, from storage/reports. */
    public function downloadRun(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $run = null;
        foreach (ReportService::reportRuns(1000) as $candidate) {
            if ((int) $candidate['id'] === (int) $id) {
                $run = $candidate;
                break;
            }
        }
        if ($run === null) {
            $this->notFound('That report file does not exist.');
        }
        $fileName = basename((string) $run['file_name']);
        $bytes = $fileName === '' ? null : \App\Services\Storage\Storage::driver()->read(\App\Services\Storage\StorageDriver::PRIVATE, 'reports/' . $fileName);
        if ($bytes === null) {
            $path = BASE_PATH . '/storage/reports/' . $fileName; // reports made before Phase 3
            $bytes = $fileName !== '' && is_file($path) ? (string) file_get_contents($path) : null;
        }
        if ($bytes === null) {
            $this->notFound('That report file does not exist.');
        }
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $contentType = match ($extension) {
            'pdf' => 'application/pdf',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'csv' => 'text/csv; charset=UTF-8',
            default => 'application/octet-stream',
        };
        return new Response($bytes, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
        ]);
    }

    private function scheduleInput(Request $request): array
    {
        return [
            'name' => (string) $request->input('name', ''),
            'report_key' => (string) $request->input('report_key', ''),
            'format' => (string) $request->input('format', 'pdf'),
            'day_of_week' => (int) $request->input('day_of_week', 1),
            'time_local' => (string) $request->input('time_local', '08:00'),
            'is_active' => $request->input('is_active', 1),
        ];
    }

    /** @return array{0: string, 1: string} from/to local dates, defaulting to today. */
    private function range(Request $request): array
    {
        $from = trim((string) $request->query('from', ''));
        $to = trim((string) $request->query('to', ''));
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : Clock::today();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : $from;
        return $to < $from ? [$to, $from] : [$from, $to];
    }
}
