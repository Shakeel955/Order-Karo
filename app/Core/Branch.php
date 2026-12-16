<?php
declare(strict_types=1);

namespace App\Core;

/**
 * The one place that says which branch (outlet) the current request works on.
 * Today there is a single cafe, branch 1. New operational tables must carry branch_id and
 * new queries filter with Branch::id() / Branch::clause() instead of hard-coding a number.
 */
final class Branch
{
    public const DEFAULT_ID = 1;

    public static function id(): int
    {
        $id = Env::int('BRANCH_ID', self::DEFAULT_ID);
        return $id > 0 ? $id : self::DEFAULT_ID;
    }

    /** SQL fragment such as "o.branch_id = 1" for the current branch. Safe: the id is an integer. */
    public static function clause(string $alias = ''): string
    {
        return ($alias !== '' ? $alias . '.' : '') . 'branch_id = ' . self::id();
    }
}
