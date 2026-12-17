<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;

/** Staff attendance (clock in/out), roster and a monthly payroll sheet (Phase 7). */
final class StaffHrService
{
    public static function openShift(int $userId): ?array
    {
        try {
            return Database::fetch('SELECT * FROM staff_attendance WHERE user_id = ? AND clock_out IS NULL ORDER BY id DESC LIMIT 1', [$userId]);
        } catch (\Throwable) {
            return null; // tables not created yet
        }
    }

    public static function clockIn(int $userId): void
    {
        if (self::openShift($userId) !== null) {
            throw new DomainException('You are already clocked in.');
        }
        Database::insert('staff_attendance', ['user_id' => $userId, 'clock_in' => now_utc()]);
    }

    public static function clockOut(int $userId): void
    {
        $open = self::openShift($userId) ?? throw new DomainException('You are not clocked in.');
        Database::update('staff_attendance', ['clock_out' => now_utc()], ['id' => (int) $open['id']]);
    }

    public static function staff(): array
    {
        return Database::fetchAll(
            "SELECT u.id, u.full_name, u.role, COALESCE(p.hourly_rate_paisa, 0) AS hourly_rate_paisa
             FROM users u LEFT JOIN staff_pay p ON p.user_id = u.id
             WHERE u.role <> 'customer' AND u.is_active = TRUE ORDER BY u.full_name"
        );
    }

    public static function setRate(int $userId, int $ratePaisa): void
    {
        if ($ratePaisa < 0) {
            throw new DomainException('The hourly rate cannot be negative.');
        }
        Database::run('DELETE FROM staff_pay WHERE user_id = ?', [$userId]);
        Database::insert('staff_pay', ['user_id' => $userId, 'hourly_rate_paisa' => $ratePaisa]);
    }

    public static function addRoster(int $userId, string $date, string $start, string $end): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end) || $end <= $start) {
            throw new DomainException('Enter a date and a start time that is before the end time.');
        }
        Database::insert('staff_roster', ['user_id' => $userId, 'work_date' => $date, 'start_time' => $start, 'end_time' => $end]);
    }

    public static function deleteRoster(int $id): void
    {
        Database::run('DELETE FROM staff_roster WHERE id = ?', [$id]);
    }

    public static function roster(string $from, string $to): array
    {
        return Database::fetchAll(
            'SELECT r.*, u.full_name FROM staff_roster r JOIN users u ON u.id = r.user_id WHERE r.work_date >= ? AND r.work_date <= ? ORDER BY r.work_date, r.start_time, u.full_name',
            [$from, $to]
        );
    }

    /** Hours worked and pay per person for a month (YYYY-MM, cafe time). Open shifts count until now. */
    public static function payroll(string $month): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            throw new DomainException('Month must look like 2026-12.');
        }
        [$startUtc] = Clock::dayRange($month . '-01');
        $next = (new \DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m-d');
        [$endUtc] = Clock::dayRange($next);
        $rows = Database::fetchAll(
            'SELECT a.user_id, a.clock_in, a.clock_out FROM staff_attendance a WHERE a.clock_in >= ? AND a.clock_in < ?',
            [$startUtc, $endUtc]
        );
        $seconds = [];
        foreach ($rows as $r) {
            $out = $r['clock_out'] ?? now_utc();
            $seconds[(int) $r['user_id']] = ($seconds[(int) $r['user_id']] ?? 0) + max(0, strtotime($out . ' UTC') - strtotime($r['clock_in'] . ' UTC'));
        }
        $sheet = [];
        foreach (self::staff() as $s) {
            $hours = round(($seconds[(int) $s['id']] ?? 0) / 3600, 2);
            $sheet[] = ['name' => $s['full_name'], 'role' => $s['role'], 'hours' => $hours, 'rate_paisa' => (int) $s['hourly_rate_paisa'],
                'pay_paisa' => (int) round($hours * (int) $s['hourly_rate_paisa'])];
        }
        return $sheet;
    }
}
