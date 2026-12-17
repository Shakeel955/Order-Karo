<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;

/**
 * Simple double-entry accounting (Phase 7). Entries are derived from the real records (paid orders, refunds,
 * wallet top-ups, expenses, goods received) by post(), which is safe to run any number of times: every source
 * record is posted once (unique source_type + source_id), so the journal always matches the sales.
 */
final class AccountingService
{
    private static array $ids = [];

    private static function acct(string $code): int
    {
        return self::$ids[$code] ??= (int) Database::value('SELECT id FROM accounts WHERE code = ?', [$code]);
    }

    private static function cashAccount(string $method): string
    {
        return match ($method) { 'cash' => '1000', 'wallet' => '2000', default => '1100' };
    }

    /** @param array<int,array{0:string,1:int,2:int}> $lines [account code, debit, credit] */
    private static function entry(string $utc, string $memo, string $type, int $sourceId, array $lines): bool
    {
        $lines = array_values(array_filter($lines, fn (array $l) => $l[1] !== 0 || $l[2] !== 0));
        if ($lines === [] || array_sum(array_column($lines, 1)) !== array_sum(array_column($lines, 2))) {
            return false; // never post an unbalanced entry
        }
        if (Database::exists('SELECT 1 FROM journal_entries WHERE source_type = ? AND source_id = ?', [$type, $sourceId])) {
            return false;
        }
        Database::transaction(function () use ($utc, $memo, $type, $sourceId, $lines): void {
            $id = Database::insert('journal_entries', [
                'entry_date' => Clock::format($utc, 'Y-m-d'), 'memo' => mb_substr($memo, 0, 200),
                'source_type' => $type, 'source_id' => $sourceId, 'created_at' => now_utc(),
            ]);
            foreach ($lines as [$code, $debit, $credit]) {
                Database::insert('journal_lines', ['entry_id' => $id, 'account_id' => self::acct($code), 'debit_paisa' => $debit, 'credit_paisa' => $credit]);
            }
        });
        return true;
    }

    /** Posts everything not yet in the journal; returns how many entries were added. */
    public static function post(): int
    {
        $n = 0;
        // Paid orders: money in, sales net of tax, tax payable.
        foreach (Database::fetchAll(
            "SELECT p.id, p.method, p.amount_paisa, p.confirmed_at, p.created_at, o.number, o.tax_paisa, o.total_paisa
             FROM payments p JOIN orders o ON o.id = p.order_id
             WHERE p.status = 'paid' AND NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.source_type = 'payment' AND j.source_id = p.id)
             ORDER BY p.id LIMIT 500"
        ) as $p) {
            $amount = (int) $p['amount_paisa'];
            $tax = (int) $p['total_paisa'] > 0 ? (int) round((int) $p['tax_paisa'] * $amount / (int) $p['total_paisa']) : 0;
            $n += self::entry((string) ($p['confirmed_at'] ?? $p['created_at']), 'Sale, order ' . $p['number'] . ' (' . $p['method'] . ')', 'payment', (int) $p['id'], [
                [self::cashAccount((string) $p['method']), $amount, 0], ['4000', 0, $amount - $tax], ['2100', 0, $tax],
            ]) ? 1 : 0;
        }
        foreach (Database::fetchAll(
            "SELECT r.id, r.method, r.amount_paisa, r.created_at, o.number FROM refunds r JOIN orders o ON o.id = r.order_id
             WHERE r.status = 'completed' AND NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.source_type = 'refund' AND j.source_id = r.id) ORDER BY r.id LIMIT 500"
        ) as $r) {
            $a = (int) $r['amount_paisa'];
            $n += self::entry((string) $r['created_at'], 'Refund, order ' . $r['number'], 'refund', (int) $r['id'], [
                ['4100', $a, 0], [self::cashAccount((string) $r['method']), 0, $a],
            ]) ? 1 : 0;
        }
        foreach (Database::fetchAll(
            "SELECT t.id, t.amount_paisa, t.shift_id, t.created_at FROM wallet_transactions t
             WHERE t.type = 'topup' AND NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.source_type = 'topup' AND j.source_id = t.id) ORDER BY t.id LIMIT 500"
        ) as $t) {
            $a = (int) $t['amount_paisa'];
            $n += self::entry((string) $t['created_at'], 'Wallet top-up', 'topup', (int) $t['id'], [
                [$t['shift_id'] !== null ? '1000' : '1100', $a, 0], ['2000', 0, $a],
            ]) ? 1 : 0;
        }
        foreach (Database::fetchAll(
            "SELECT e.id, e.expense_date, e.amount_paisa, e.description, c.name AS category FROM expenses e JOIN expense_categories c ON c.id = e.category_id
             WHERE NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.source_type = 'expense' AND j.source_id = e.id) ORDER BY e.id LIMIT 500"
        ) as $e) {
            $a = (int) $e['amount_paisa'];
            $n += self::entry((string) $e['expense_date'] . ' 12:00:00', 'Expense: ' . $e['category'] . ($e['description'] ? ' - ' . $e['description'] : ''), 'expense', (int) $e['id'], [
                ['6000', $a, 0], ['1000', 0, $a],
            ]) ? 1 : 0;
        }
        foreach (Database::fetchAll(
            "SELECT g.id, g.quantity_milli, g.unit_cost_paisa, g.created_at, si.name FROM goods_received g JOIN stock_items si ON si.id = g.stock_item_id
             WHERE NOT EXISTS (SELECT 1 FROM journal_entries j WHERE j.source_type = 'goods' AND j.source_id = g.id) ORDER BY g.id LIMIT 500"
        ) as $g) {
            $a = (int) round((int) $g['quantity_milli'] * (int) $g['unit_cost_paisa'] / 1000);
            $n += self::entry((string) $g['created_at'], 'Goods received: ' . $g['name'], 'goods', (int) $g['id'], [
                ['1200', $a, 0], ['2200', 0, $a],
            ]) ? 1 : 0;
        }
        return $n;
    }

    /** Debit and credit totals per account between two local dates (inclusive). */
    public static function trialBalance(string $from, string $to): array
    {
        return Database::fetchAll(
            'SELECT a.code, a.name, a.type, COALESCE(SUM(x.debit_paisa), 0) AS debit, COALESCE(SUM(x.credit_paisa), 0) AS credit
             FROM accounts a
             LEFT JOIN (SELECT l.account_id, l.debit_paisa, l.credit_paisa FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                        WHERE e.entry_date >= ? AND e.entry_date <= ?) x ON x.account_id = a.id
             GROUP BY a.id, a.code, a.name, a.type ORDER BY a.code',
            [$from, $to]
        );
    }

    /** Profit and loss: income (sales less refunds) minus expenses. */
    public static function profitAndLoss(string $from, string $to): array
    {
        $tb = array_column(self::trialBalance($from, $to), null, 'code');
        $v = fn (string $c, string $side): int => (int) ($tb[$c][$side] ?? 0);
        $sales = $v('4000', 'credit');
        $refunds = $v('4100', 'debit');
        $expenses = $v('6000', 'debit');
        return ['sales' => $sales, 'refunds' => $refunds, 'net_sales' => $sales - $refunds, 'expenses' => $expenses, 'profit' => $sales - $refunds - $expenses];
    }

    /** Every movement on cash in hand, oldest first, with a running balance. */
    public static function cashBook(string $from, string $to): array
    {
        $opening = (int) Database::value(
            "SELECT COALESCE(SUM(l.debit_paisa - l.credit_paisa), 0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
             JOIN accounts a ON a.id = l.account_id WHERE a.code = '1000' AND e.entry_date < ?", [$from]
        );
        $rows = Database::fetchAll(
            "SELECT e.entry_date, e.memo, l.debit_paisa, l.credit_paisa FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
             JOIN accounts a ON a.id = l.account_id WHERE a.code = '1000' AND e.entry_date >= ? AND e.entry_date <= ? ORDER BY e.entry_date, e.id",
            [$from, $to]
        );
        $balance = $opening;
        foreach ($rows as &$r) {
            $balance += (int) $r['debit_paisa'] - (int) $r['credit_paisa'];
            $r['balance'] = $balance;
        }
        unset($r);
        return ['opening' => $opening, 'rows' => $rows, 'closing' => $balance];
    }
}
