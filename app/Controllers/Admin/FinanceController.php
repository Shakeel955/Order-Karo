<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Services\ExpenseService;
use App\Services\LoyaltyService;
use App\Services\NotificationService;
use App\Services\ReportService;
use App\Services\ShiftService;
use App\Services\WalletService;

/**
 * Admin finance: expenses and profit (P3-EXP), daily reconciliation (P3-REC),
 * shifts (P3-SHF) and wallet/loyalty corrections (P3-WAL-08).
 * Money typed in rupees is converted to paisa here; services take paisa.
 */
final class FinanceController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $from = trim((string) $request->query('from', '')) ?: null;
        $to = trim((string) $request->query('to', '')) ?: null;
        return $this->view('admin/finance/index', [
            'activeNav' => 'finance',
            'title' => 'Finance',
            'from' => $from,
            'to' => $to,
            'expenses' => ExpenseService::list($from, $to),
            'categories' => ExpenseService::categories(true),
            'profit' => [
                'day' => ExpenseService::profitSummary('day'),
                'week' => ExpenseService::profitSummary('week'),
                'month' => ExpenseService::profitSummary('month'),
            ],
            'shifts' => ShiftService::listShifts(null, 20),
            'wallets' => WalletService::adminList(''),
            'today' => Clock::today(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    // ---------- Expenses ----------

    public function storeExpense(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        ExpenseService::save($this->expenseInput($request), null, $admin, $request->file('receipt'));
        return $this->redirect('/admin/finance', 'The expense was recorded.');
    }

    public function updateExpense(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        ExpenseService::save($this->expenseInput($request), (int) $id, $admin, $request->file('receipt'));
        return $this->redirect('/admin/finance', 'The expense was saved.');
    }

    public function deleteExpense(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        ExpenseService::delete((int) $id, $admin);
        return $this->redirect('/admin/finance', 'The expense was deleted.');
    }

    private function expenseInput(Request $request): array
    {
        return [
            'expense_date' => (string) $request->input('expense_date', ''),
            'amount_paisa' => Money::toPaisa((string) $request->input('amount', '0')),
            'category_id' => (int) $request->input('category_id', 0),
            'payee' => (string) $request->input('payee', ''),
            'description' => (string) $request->input('description', ''),
        ];
    }

    // ---------- Expense categories ----------

    public function storeCategory(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        ExpenseService::saveCategory((string) $request->input('name', ''), null, $admin);
        return $this->redirect('/admin/finance', 'The expense category was added.');
    }

    public function updateCategory(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        ExpenseService::saveCategory((string) $request->input('name', ''), (int) $id, $admin);
        return $this->redirect('/admin/finance', 'The expense category was saved.');
    }

    public function categoryActive(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $active = $this->activeInput($request, ExpenseService::categories(true), (int) $id);
        ExpenseService::setCategoryActive((int) $id, $active, $admin);
        return $this->redirect('/admin/finance', $active ? 'The category was restored.' : 'The category was deactivated.');
    }

    public function deleteCategory(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        ExpenseService::deleteCategory((int) $id, $admin);
        return $this->redirect('/admin/finance', 'The expense category was deleted.');
    }

    // ---------- Daily reconciliation ----------

    public function reconciliation(Request $request): Response
    {
        Auth::require(['admin']);
        $date = $this->dateInput($request->query('date'));
        return $this->view('admin/finance/reconciliation', [
            'activeNav' => 'finance',
            'title' => 'Daily reconciliation',
            'date' => $date,
            'today' => Clock::today(),
            'reconciliation' => ReportService::reconciliation($date),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function lockDay(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $date = $this->dateInput($request->input('date'));
        ReportService::lockDay($date, $admin, trim((string) $request->input('note', '')) ?: null);
        return $this->redirect(
            '/admin/finance/reconciliation?date=' . $date,
            $date . ' is locked. Corrections from now on are new entries dated today.'
        );
    }

    public function onlineCsv(Request $request): Response
    {
        Auth::require(['admin']);
        $date = $this->dateInput($request->query('date'));
        return new Response(ReportService::onlineCsv($date), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="online-payments-' . $date . '.csv"',
        ]);
    }

    // ---------- Shifts ----------

    public function shifts(Request $request): Response
    {
        Auth::require(['admin']);
        $date = trim((string) $request->query('date', ''));
        return $this->view('admin/finance/shifts', [
            'activeNav' => 'finance',
            'title' => 'Shifts',
            'date' => $date,
            'shifts' => ShiftService::listShifts($date !== '' ? $date : null),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function forceCloseShift(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $counted = trim((string) $request->input('counted_cash', ''));
        $shift = ShiftService::forceClose(
            (int) $id,
            $admin,
            (string) $request->input('reason', ''),
            $counted === '' ? null : Money::toPaisa($counted)
        );
        return $this->redirect(
            '/admin/finance/shifts/' . (int) $shift['id'] . '/report',
            'Shift #' . $shift['id'] . ' was force-closed. Difference: ' . money($shift['difference_paisa']) . '.'
        );
    }

    public function shiftReport(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        $shift = ShiftService::byId((int) $id);
        if ($shift === null) {
            $this->notFound('That shift does not exist.');
        }
        return $this->view('admin/finance/shift-report', [
            'activeNav' => 'finance',
            'title' => 'Shift #' . $shift['id'] . ' report',
            'shift' => $shift,
            'totals' => ShiftService::totals($shift),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    // ---------- Wallets and loyalty ----------

    public function wallets(Request $request): Response
    {
        Auth::require(['admin']);
        $q = trim((string) $request->query('q', ''));
        return $this->view('admin/finance/wallets', [
            'activeNav' => 'finance',
            'title' => 'Wallets',
            'q' => $q,
            'wallets' => WalletService::adminList($q),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function walletDetail(Request $request, string $userId): Response
    {
        Auth::require(['admin']);
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $userId]);
        if ($user === null) {
            $this->notFound('That user does not exist.');
        }
        return $this->view('admin/finance/wallet-detail', [
            'activeNav' => 'finance',
            'title' => 'Wallet — ' . $user['full_name'],
            'user' => $user,
            'balance' => WalletService::balance((int) $userId),
            'statement' => WalletService::statement((int) $userId),
            'loyaltyBalance' => LoyaltyService::balance((int) $userId),
            'loyaltyHistory' => LoyaltyService::history((int) $userId),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function correctWallet(Request $request, string $userId): Response
    {
        $admin = Auth::require(['admin']);
        $amount = trim((string) $request->input('amount', ''));
        if (!is_numeric(str_replace(',', '', $amount))) {
            throw new DomainException('Enter a correction amount in rupees, for example 50 or -50.');
        }
        WalletService::correct((int) $userId, Money::toPaisa($amount), (string) $request->input('reason', ''), $admin);
        return $this->redirect('/admin/finance/wallets/' . (int) $userId, 'Wallet correction recorded. Past entries are unchanged.');
    }

    public function correctLoyalty(Request $request, string $userId): Response
    {
        $admin = Auth::require(['admin']);
        LoyaltyService::adjust(
            (int) $userId,
            (int) $request->input('points', 0),
            (string) $request->input('reason', ''),
            $admin
        );
        return $this->redirect('/admin/finance/wallets/' . (int) $userId, 'Loyalty correction recorded.');
    }

    /** Explicit is_active from the form, or a toggle of the current row when absent. */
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

    private function dateInput(mixed $date): string
    {
        $date = trim((string) $date);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : Clock::today();
    }
}
