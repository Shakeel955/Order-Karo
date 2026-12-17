<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * Thin PDO wrapper. Every query goes through a prepared statement with bound values,
 * so user input can never be read as SQL (NFR-06).
 */
final class Database
{
    private static ?PDO $pdo = null;
    private static int $depth = 0;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = self::connect(Env::get('DB_DATABASE', 'order_karo'));
        }
        return self::$pdo;
    }

    public static function driver(): string
    {
        return strtolower((string) Env::get('DB_DRIVER', 'mysql'));
    }

    /** Opens a connection. Without a database name it connects to the server only (used by setup). */
    public static function connect(?string $database = null): PDO
    {
        $driver = self::driver();
        // null = server only. MySQL connects without a database; Postgres needs one, so it uses DB_DATABASE.
        $database ??= $driver === 'pgsql' ? (string) Env::get('DB_DATABASE', 'postgres') : '';
        $dsn = $driver === 'pgsql'
            ? sprintf(
                'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
                Env::get('DB_HOST', '127.0.0.1'),
                Env::get('DB_PORT', '5432'),
                $database,
                Env::get('DB_SSLMODE', 'require')
            )
            : sprintf(
                'mysql:host=%s;port=%s;charset=utf8mb4',
                Env::get('DB_HOST', '127.0.0.1'),
                Env::get('DB_PORT', '3306')
            ) . ($database !== '' ? ';dbname=' . $database : '');
        $pdo = new PDO($dsn, Env::get('DB_USERNAME', 'root'), (string) Env::get('DB_PASSWORD', ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => $driver === 'pgsql',
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        if ($driver === 'pgsql') {
            $pdo->exec("SET TIME ZONE 'UTC'");
        } else {
            // XAMPP's MariaDB runs without strict mode. Turn it on so a bad value is rejected
            // with an error instead of being silently cut or changed. Times are UTC (NFR-14).
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION', time_zone = '+00:00'");
        }
        return $pdo;
    }

    /** Points the app at another connection. Used by setup and the test runner. */
    public static function useConnection(PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        self::bind($stmt, $params);
        $stmt->execute();
        return $stmt;
    }

    /** First row, or null. */
    public static function fetch(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** All rows. */
    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** First column of the first row, or null. */
    public static function value(string $sql, array $params = []): mixed
    {
        $value = self::run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    /** Flat list of the first column of every row. */
    public static function column(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function exists(string $sql, array $params = []): bool
    {
        return (int) self::value("SELECT EXISTS($sql)", $params) === 1;
    }

    public static function tableExists(string $table): bool
    {
        if (self::driver() === 'pgsql') {
            return self::exists(
                "SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = ?",
                [$table]
            );
        }
        return self::value('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]) !== null;
    }

    public static function insert(string $table, array $data): int
    {
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::name($table),
            implode(', ', array_map(self::name(...), array_keys($data))),
            implode(', ', array_fill(0, count($data), '?'))
        );
        if (self::driver() === 'pgsql') {
            return (int) self::value($sql . ' RETURNING id', array_values($data));
        }
        self::run($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    /** Inserts a row into a table without an identity/serial id column. */
    public static function insertNoId(string $table, array $data): void
    {
        $columns = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::name($table),
            implode(', ', array_map(self::name(...), $columns)),
            implode(', ', array_fill(0, count($columns), '?'))
        );
        self::run($sql, array_values($data));
    }

    public static function insertIgnore(string $table, array $data): int
    {
        $columns = array_keys($data);
        $sql = self::driver() === 'pgsql'
            ? 'INSERT INTO ' . self::name($table) . ' (' . implode(', ', array_map(self::name(...), $columns))
                . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ') ON CONFLICT DO NOTHING'
            : 'INSERT IGNORE INTO ' . self::name($table) . ' (' . implode(', ', array_map(self::name(...), $columns))
                . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        return self::run($sql, array_values($data))->rowCount();
    }

    /** Inserts a row or updates the listed columns when the conflict key already exists. */
    public static function upsert(
        string $table,
        array $data,
        array $conflictColumns,
        array $updateColumns
    ): int {
        $columns = array_keys($data);
        $insert = 'INSERT INTO ' . self::name($table) . ' (' . implode(', ', array_map(self::name(...), $columns))
            . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        if (self::driver() === 'pgsql') {
            $updates = implode(', ', array_map(
                fn (string $column): string => self::name($column) . ' = EXCLUDED.' . self::name($column),
                $updateColumns
            ));
            $conflicts = implode(', ', array_map(self::name(...), $conflictColumns));
            $sql = $insert . ' ON CONFLICT (' . $conflicts . ') DO UPDATE SET ' . $updates;
        } else {
            $updates = implode(', ', array_map(
                fn (string $column): string => self::name($column) . ' = VALUES(' . self::name($column) . ')',
                $updateColumns
            ));
            $sql = $insert . ' ON DUPLICATE KEY UPDATE ' . $updates;
        }
        return self::run($sql, array_values($data))->rowCount();
    }

    public static function update(string $table, array $data, array $where): int
    {
        $set = implode(', ', array_map(fn ($c) => self::name($c) . ' = ?', array_keys($data)));
        [$whereSql, $whereParams] = self::where($where);
        return self::run('UPDATE ' . self::name($table) . " SET $set WHERE $whereSql", [...array_values($data), ...$whereParams])->rowCount();
    }

    public static function delete(string $table, array $where): int
    {
        [$whereSql, $whereParams] = self::where($where);
        return self::run('DELETE FROM ' . self::name($table) . " WHERE $whereSql", $whereParams)->rowCount();
    }

    /**
     * Runs $work inside a transaction and returns what $work returns. If $work throws,
     * everything it wrote is rolled back (NFR-05). Nested calls use savepoints.
     */
    public static function transaction(callable $work): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            $savepoint = 'sp' . (++self::$depth);
            try {
                $pdo->exec("SAVEPOINT $savepoint");
                $result = $work();
                if (!$pdo->inTransaction()) {
                    // The database rolled everything back (a deadlock) and some code inside swallowed the error.
                    throw self::deadlock('The database rolled back this transaction.');
                }
                $pdo->exec("RELEASE SAVEPOINT $savepoint");
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    try {
                        $pdo->exec("ROLLBACK TO SAVEPOINT $savepoint");
                    } catch (\Throwable) {
                        // keep the original error
                    }
                }
                throw $e;
            } finally {
                self::$depth--;
            }
        }
        // Outermost transaction. A deadlock rolls the whole transaction back, so it is safe to run it again:
        // under a lunch rush two orders can lock the same rows in opposite order (standard database behaviour).
        for ($attempt = 1; ; $attempt++) {
            $pdo->beginTransaction();
            try {
                $result = $work();
                $pdo->commit();
                return $result;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($attempt < 6 && self::isDeadlock($e)) {
                    self::$depth = 0;
                    usleep(random_int(15000, 90000) * $attempt);
                    continue;
                }
                throw $e;
            }
        }
    }

    private static function deadlock(string $message): \PDOException
    {
        $e = new \PDOException($message);
        $e->errorInfo = ['40001', 1213, $message];
        return $e;
    }

    /** True for a deadlock or serialization failure (MySQL 1213 / SQLSTATE 40001, Postgres 40P01). */
    public static function isDeadlock(\Throwable $e): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof \PDOException) {
                $state = (string) ($x->errorInfo[0] ?? $x->getCode());
                if ($state === '40001' || $state === '40P01') {
                    return true;
                }
            }
        }
        return false;
    }

    /** Turns ['a' => 1, 'b' => null] into "a = ? AND b IS NULL" with its values. */
    private static function where(array $where): array
    {
        $parts = [];
        $params = [];
        foreach ($where as $column => $value) {
            if ($value === null) {
                $parts[] = self::name($column) . ' IS NULL';
            } else {
                $parts[] = self::name($column) . ' = ?';
                $params[] = $value;
            }
        }
        return [$parts === [] ? '1 = 1' : implode(' AND ', $parts), $params];
    }

    private static function bind(PDOStatement $stmt, array $params): void
    {
        $position = 1;
        foreach ($params as $key => $value) {
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            is_int($key) ? $stmt->bindValue($position, $value, $type) : $stmt->bindValue($key, $value, $type);
            $position++;
        }
    }

    /** Table and column names come from code, never from input. This is a second guard. */
    private static function name(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new \InvalidArgumentException("Unsafe SQL identifier: $identifier");
        }
        return self::driver() === 'pgsql' ? '"' . $identifier . '"' : '`' . $identifier . '`';
    }
}
