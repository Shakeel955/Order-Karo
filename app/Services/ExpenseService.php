<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;

/**
 * Expenses and profit summary (P3-EXP-01 to 04).
 */
final class ExpenseService
{
    public const DEFAULT_CATEGORIES = ['Rent', 'Salaries', 'Utilities', 'Supplies', 'Other'];

    public static function categories(bool $includeInactive = false): array
    {
        self::ensureDefaults();
        return Database::fetchAll(
            'SELECT * FROM expense_categories ' . ($includeInactive ? '' : 'WHERE is_active = TRUE') . ' ORDER BY name'
        );
    }

    public static function ensureDefaults(): void
    {
        if ((int) Database::value('SELECT COUNT(*) FROM expense_categories') === 0) {
            foreach (self::DEFAULT_CATEGORIES as $name) {
                Database::insertIgnore(
                    'expense_categories',
                    ['name' => $name, 'created_at' => now_utc(), 'updated_at' => now_utc()]
                );
            }
        }
    }

    public static function saveCategory(string $name, ?int $id, array $actor): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw new DomainException('Give the expense category a name.');
        }
        if ($id === null) {
            $id = Database::insert('expense_categories', [
                'name' => $name, 'created_at' => now_utc(), 'updated_at' => now_utc(),
            ]);
        } else {
            Database::update('expense_categories', ['name' => $name, 'updated_at' => now_utc()], ['id' => $id]);
        }
        AuditLog::record('expense_category_saved', 'expense_category', $id, null, ['name' => $name]);
        return $id;
    }

    public static function setCategoryActive(int $id, bool $active, array $actor): void
    {
        Database::update('expense_categories', ['is_active' => $active, 'updated_at' => now_utc()], ['id' => $id]);
        AuditLog::record($active ? 'expense_category_restored' : 'expense_category_deactivated', 'expense_category', $id);
    }

    public static function deleteCategory(int $id, array $actor): void
    {
        if (Database::exists('SELECT 1 FROM expenses WHERE category_id = ?', [$id])) {
            throw new DomainException('That category is in use, so it can only be deactivated, not deleted.');
        }
        $old = Database::fetch('SELECT * FROM expense_categories WHERE id = ?', [$id]);
        Database::delete('expense_categories', ['id' => $id]);
        AuditLog::record('expense_category_deleted', 'expense_category', $id, $old, null);
    }

    public static function list(?string $from = null, ?string $to = null, int $limit = 200): array
    {
        $where = '1 = 1';
        $params = [];
        if ($from) {
            $where .= ' AND e.expense_date >= ?';
            $params[] = $from;
        }
        if ($to) {
            $where .= ' AND e.expense_date <= ?';
            $params[] = $to;
        }
        return Database::fetchAll(
            "SELECT e.*, c.name AS category_name, u.full_name AS created_by_name
             FROM expenses e JOIN expense_categories c ON c.id = e.category_id
             LEFT JOIN users u ON u.id = e.created_by
             WHERE $where ORDER BY e.expense_date DESC, e.id DESC LIMIT " . (int) $limit,
            $params
        );
    }

    public static function save(array $input, ?int $id, array $actor, ?array $receiptFile = null): int
    {
        $date = trim((string) ($input['expense_date'] ?? ''));
        $amount = (int) ($input['amount_paisa'] ?? 0);
        $categoryId = (int) ($input['category_id'] ?? 0);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new DomainException('An expense needs a date.');
        }
        if ($amount <= 0) {
            throw new DomainException('An expense needs an amount above zero.');
        }
        if (!Database::exists('SELECT 1 FROM expense_categories WHERE id = ?', [$categoryId])) {
            throw new DomainException('An expense needs a category.');
        }
        self::assertDayNotLocked($date);
        $receiptPath = null;
        if ($receiptFile !== null && ($receiptFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $receiptPath = self::storeReceipt($receiptFile);
        }
        return Database::transaction(function () use ($input, $id, $actor, $date, $amount, $categoryId, $receiptPath): int {
            $fields = [
                'expense_date' => $date,
                'amount_paisa' => $amount,
                'category_id' => $categoryId,
                'payee' => trim((string) ($input['payee'] ?? '')) ?: null,
                'description' => trim((string) ($input['description'] ?? '')) ?: null,
                'updated_at' => now_utc(),
            ];
            if ($receiptPath !== null) {
                $fields['receipt_path'] = $receiptPath;
            }
            if ($id === null) {
                $id = Database::insert('expenses', $fields + [
                    'created_by' => (int) $actor['id'], 'created_at' => now_utc(),
                ]);
                AuditLog::record('expense_created', 'expense', $id, null, $fields);
            } else {
                $old = Database::fetch('SELECT * FROM expenses WHERE id = ?', [$id])
                    ?? throw new DomainException('That expense does not exist.');
                self::assertDayNotLocked((string) $old['expense_date']);
                Database::update('expenses', $fields, ['id' => $id]);
                AuditLog::record('expense_updated', 'expense', $id, $old, $fields);
            }
            return $id;
        });
    }

    public static function delete(int $id, array $actor): void
    {
        $old = Database::fetch('SELECT * FROM expenses WHERE id = ?', [$id])
            ?? throw new DomainException('That expense does not exist.');
        self::assertDayNotLocked((string) $old['expense_date']);
        Database::delete('expenses', ['id' => $id]);
        AuditLog::record('expense_deleted', 'expense', $id, $old, null);
    }

    /** Locked days cannot be changed; corrections are new entries (P3-REC-02). */
    public static function assertDayNotLocked(string $localDate): void
    {
        if (Database::exists('SELECT 1 FROM daily_closings WHERE closing_date = ?', [$localDate])) {
            throw new DomainException(
                $localDate . ' is locked by daily reconciliation. '
                . 'Record a correction dated today that refers to that day instead.'
            );
        }
    }

    private static function storeReceipt(array $file): string
    {
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new DomainException('The receipt photo could not be uploaded.');
        }
        if ((int) ($file['size'] ?? 0) > 5 * 1024 * 1024) {
            throw new DomainException('The receipt photo can be at most 5 MB.');
        }
        $mime = mime_content_type((string) $file['tmp_name']);
        $extension = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
        if ($extension === null) {
            throw new DomainException('The receipt photo must be a JPG, PNG or WebP image.');
        }
        $name = 'expense-' . gmdate('YmdHis') . '-' . random_token(4) . '.' . $extension;
        // Receipts are private: kept in private storage and opened only through the admin-checked /admin/files route.
        $work = sys_get_temp_dir() . '/' . $name;
        if (!@move_uploaded_file((string) $file['tmp_name'], $work) && !@copy((string) $file['tmp_name'], $work)) {
            throw new DomainException('The receipt photo could not be saved.');
        }
        try {
            \App\Services\Storage\Storage::driver()->put(\App\Services\Storage\StorageDriver::PRIVATE, 'receipts/' . $name, $work, $mime);
        } catch (\Throwable $e) {
            @unlink($work);
            \App\Core\Logger::error('Receipt storage failed: ' . $e->getMessage());
            throw new DomainException('The receipt photo could not be saved. Please try again.');
        }
        return 'receipts/' . $name;
    }

    /**
     * Profit summary (P3-EXP-04): sales after refunds and excluding tax,
     * minus expenses, by day/week/month.
     */
    public static function profitSummary(string $period, ?string $anchorDate = null): array
    {
        $anchor = new \DateTime($anchorDate ?? Clock::today(), Clock::zone());
        [$from, $to, $label] = match ($period) {
            'week' => [
                (clone $anchor)->modify('monday this week')->format('Y-m-d'),
                (clone $anchor)->modify('sunday this week')->format('Y-m-d'),
                'Week of ' . (clone $anchor)->modify('monday this week')->format('d M Y'),
            ],
            'month' => [
                $anchor->format('Y-m-01'),
                $anchor->format('Y-m-t'),
                $anchor->format('F Y'),
            ],
            default => [$anchor->format('Y-m-d'), $anchor->format('Y-m-d'), $anchor->format('d M Y')],
        };
        [$startUtc] = Clock::dayRange($from);
        [, $endUtc] = Clock::dayRange($to);

        $sales = (int) Database::value(
            "SELECT COALESCE(SUM(p.amount_paisa), 0) FROM payments p
             WHERE p.status = 'paid' AND p.purpose = 'order' AND p.confirmed_at >= ? AND p.confirmed_at < ?",
            [$startUtc, $endUtc]
        );
        $tax = (int) Database::value(
            "SELECT COALESCE(SUM(o.tax_paisa), 0) FROM orders o
             JOIN payments p ON p.order_id = o.id AND p.status = 'paid' AND p.purpose = 'order'
             WHERE p.confirmed_at >= ? AND p.confirmed_at < ?",
            [$startUtc, $endUtc]
        );
        $refunds = (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM refunds
             WHERE status = 'completed' AND completed_at >= ? AND completed_at < ?",
            [$startUtc, $endUtc]
        );
        $expenses = (int) Database::value(
            'SELECT COALESCE(SUM(amount_paisa), 0) FROM expenses WHERE expense_date >= ? AND expense_date <= ?',
            [$from, $to]
        );
        $netSales = $sales - $refunds - $tax;
        return [
            'period' => $period,
            'label' => $label,
            'from' => $from,
            'to' => $to,
            'sales_paisa' => $sales,
            'refunds_paisa' => $refunds,
            'tax_paisa' => $tax,
            'net_sales_paisa' => $netSales,
            'expenses_paisa' => $expenses,
            'profit_paisa' => $netSales - $expenses,
        ];
    }
}
