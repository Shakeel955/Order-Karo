<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Time helpers. The database and PHP keep every time in UTC; people see Asia/Karachi (NFR-14).
 */
final class Clock
{
    public static function zone(): \DateTimeZone
    {
        static $zone = null;
        return $zone ??= new \DateTimeZone((string) Config::get('timezone', 'Asia/Karachi'));
    }

    private static function utc(): \DateTimeZone
    {
        static $utc = null;
        return $utc ??= new \DateTimeZone('UTC');
    }

    /** Current time as stored in the database. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** Today's date in the cafe's time zone. Order numbers restart on this date (BR-13). */
    public static function today(): string
    {
        return (new \DateTime('now', self::zone()))->format('Y-m-d');
    }

    /** Formats a stored UTC time for people, for example "07 Dec 2026, 13:05". */
    public static function format(?string $utc, string $pattern = 'd M Y, H:i'): string
    {
        return $utc ? self::local($utc)->format($pattern) : '';
    }

    public static function time(?string $utc): string
    {
        return self::format($utc, 'H:i');
    }

    public static function date(?string $utc): string
    {
        return self::format($utc, 'd M Y');
    }

    /** ISO 8601 in UTC, which JavaScript turns into local time. */
    public static function iso(?string $utc): ?string
    {
        return $utc ? self::local($utc)->setTimezone(self::utc())->format('Y-m-d\TH:i:s\Z') : null;
    }

    /** A local date (Y-m-d) as a UTC range [start, end) for "today's" lists. */
    public static function dayRange(?string $localDate = null): array
    {
        $start = new \DateTime($localDate ?? self::today(), self::zone());
        $end = (clone $start)->modify('+1 day');
        return [$start->setTimezone(self::utc())->format('Y-m-d H:i:s'), $end->setTimezone(self::utc())->format('Y-m-d H:i:s')];
    }

    /** A datetime-local input value (cafe time) as a stored UTC time. */
    public static function fromLocalInput(?string $local): ?string
    {
        if (!$local) {
            return null;
        }
        $date = \DateTime::createFromFormat('Y-m-d\TH:i', $local, self::zone()) ?: \DateTime::createFromFormat('Y-m-d\TH:i:s', $local, self::zone());
        return $date === false ? null : $date->setTimezone(self::utc())->format('Y-m-d H:i:s');
    }

    /** A stored UTC time as a datetime-local input value. */
    public static function toLocalInput(?string $utc): string
    {
        return $utc ? self::local($utc)->format('Y-m-d\TH:i') : '';
    }

    public static function addSeconds(int $seconds, ?string $from = null): string
    {
        return gmdate('Y-m-d H:i:s', ($from === null ? time() : strtotime($from . ' UTC')) + $seconds);
    }

    public static function addMinutes(int $minutes, ?string $from = null): string
    {
        return self::addSeconds($minutes * 60, $from);
    }

    /** Whole minutes between a stored UTC time and now. */
    public static function minutesSince(string $utc): int
    {
        return (int) floor((time() - strtotime($utc . ' UTC')) / 60);
    }

    public static function secondsSince(string $utc): int
    {
        return time() - strtotime($utc . ' UTC');
    }

    /** "Good morning", "Good afternoon" or "Good evening" in the cafe's time zone. */
    public static function greeting(): string
    {
        $hour = (int) (new \DateTime('now', self::zone()))->format('G');
        return match (true) {
            $hour < 12 => 'Good morning',
            $hour < 17 => 'Good afternoon',
            default => 'Good evening',
        };
    }

    private static function local(string $utc): \DateTime
    {
        return (new \DateTime($utc, self::utc()))->setTimezone(self::zone());
    }
}
