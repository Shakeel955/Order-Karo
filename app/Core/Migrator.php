<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Applies the numbered SQL files in database/migrations, each once, in order (NFR-11).
 */
final class Migrator
{
    /** Applies every migration not applied yet. Returns the file names it ran. */
    public static function run(?PDO $pdo = null): array
    {
        $pdo ??= Database::pdo();
        if (Database::driver() === 'pgsql') {
            $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(190) NOT NULL, applied_at TIMESTAMP NOT NULL, PRIMARY KEY (version))');
        } else {
            $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(190) NOT NULL, applied_at DATETIME NOT NULL, PRIMARY KEY (version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        }
        $done = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $applied = [];
        $directory = Database::driver() === 'pgsql' ? 'migrations-pgsql' : 'migrations';
        $files = glob(BASE_PATH . '/database/' . $directory . '/*.sql') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $version = basename($file);
            if (in_array($version, $done, true)) {
                continue;
            }
            foreach (self::statements((string) file_get_contents($file)) as $statement) {
                $pdo->exec($statement);
            }
            $stmt = $pdo->prepare('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)');
            $stmt->execute([$version, now_utc()]);
            $applied[] = $version;
        }
        return $applied;
    }

    /** Splits a SQL file into single statements. Comment lines start with --. */
    public static function statements(string $sql): array
    {
        $statements = [];
        $current = '';
        $quote = null;
        $dollar = null;
        $lineComment = false;
        $blockComment = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';
            if ($lineComment) {
                if ($char === "\n") {
                    $lineComment = false;
                    $current .= $char;
                }
                continue;
            }
            if ($blockComment) {
                if ($char === '*' && $next === '/') {
                    $blockComment = false;
                    $i++;
                }
                continue;
            }
            if ($quote !== null) {
                $current .= $char;
                if ($char === $quote && $next !== $quote) {
                    $quote = null;
                } elseif ($char === $quote && $next === $quote) {
                    $current .= $next;
                    $i++;
                }
                continue;
            }
            if ($dollar !== null) {
                $current .= $char;
                if (substr($sql, $i, strlen($dollar)) === $dollar) {
                    $current .= substr($dollar, 1);
                    $i += strlen($dollar) - 1;
                    $dollar = null;
                }
                continue;
            }
            if ($char === '-' && $next === '-') {
                $lineComment = true;
                $i++;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $blockComment = true;
                $i++;
                continue;
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $current .= $char;
                continue;
            }
            if ($char === '$' && preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*\$|^\$\$/', substr($sql, $i), $match)) {
                $dollar = $match[0];
                $current .= $dollar;
                $i += strlen($dollar) - 1;
                continue;
            }
            if ($char === ';') {
                $statement = trim($current);
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $current = '';
                continue;
            }
            $current .= $char;
        }
        $statement = trim($current);
        if ($statement !== '') {
            $statements[] = $statement;
        }
        return $statements;
    }

    /** Drops every table. Used to rebuild the test database and for a full reset. */
    public static function dropEverything(PDO $pdo): void
    {
        if (Database::driver() === 'pgsql') {
            foreach ($pdo->query(
                "SELECT tablename FROM pg_tables WHERE schemaname = 'public'"
            )->fetchAll(PDO::FETCH_COLUMN) as $table) {
                $pdo->exec('DROP TABLE IF EXISTS "' . str_replace('"', '""', (string) $table) . '" CASCADE');
            }
            return;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $table) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}
