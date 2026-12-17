<?php
declare(strict_types=1);

/**
 * Concurrency check (Phase 9): many PHP processes hit one throwaway database at the same time, like a lunch rush.
 * It proves two things that matter: every order gets a unique number, and the stock ledger never loses an update.
 *
 *   php scripts/loadtest.php                     12 workers x 10 orders, 12 workers x 10 stock deductions
 *   php scripts/loadtest.php --workers=20 --per=15
 *
 * Needs a MySQL server (the local XAMPP one). It creates and drops its own database `order_karo_load`.
 */

define('BASE_PATH', dirname(__DIR__));

$opts = getopt('', ['workers::', 'per::', 'worker::']);
$workers = max(2, (int) ($opts['workers'] ?? 12));
$per = max(1, (int) ($opts['per'] ?? 10));
$database = 'order_karo_load';

if (isset($opts['worker'])) {
    // ---- worker process: do the work, print one JSON line ----
    putenv('DB_DATABASE=' . $database);
    require BASE_PATH . '/app/bootstrap.php';
    $taker = \App\Core\Database::fetch("SELECT * FROM users WHERE username = 'hira'");
    $admin = \App\Core\Database::fetch("SELECT * FROM users WHERE username = 'admin'");
    $itemId = (int) \App\Core\Database::value('SELECT id FROM menu_items WHERE is_active = TRUE ORDER BY id LIMIT 1');
    $stockId = (int) \App\Core\Database::value("SELECT id FROM stock_items WHERE name = 'Load test flour'");
    $times = [];
    $errors = [];
    $numbers = [];
    $start = microtime(true);
    // Wait for the common start time so the processes really overlap.
    $go = (float) ($opts['worker'] ?? 0);
    while (microtime(true) < (float) getenv('LOAD_START')) { usleep(500); }
    for ($i = 0; $i < $per; $i++) {
        $t = microtime(true);
        try {
            [$order] = \App\Services\OrderService::placeCounterOrder($taker, [['menu_item_id' => $itemId, 'option_ids' => [], 'quantity' => 1]], 'Load walk-in', null, null, null);
            $numbers[] = $order['number'];
        } catch (\Throwable $e) {
            $errors[] = substr($e->getMessage(), 0, 80) . ' @ ' . implode(' < ', array_slice(array_map(fn ($f) => basename((string) ($f['file'] ?? '')) . ':' . ($f['line'] ?? '') . ' ' . ($f['function'] ?? ''), $e->getTrace()), 0, 6));
        }
        $times[] = microtime(true) - $t;
        try {
            \App\Services\StockService::adjust($stockId, -1, 'Load test use', $admin);
        } catch (\Throwable $e) {
            $errors[] = 'stock: ' . substr($e->getMessage(), 0, 120);
        }
    }
    echo json_encode(['numbers' => $numbers, 'errors' => $errors, 'times' => $times]) . "\n";
    exit(0);
}

// ---- orchestrator ----
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Migrator;
use App\Services\Seeder;
use App\Services\StockService;

$server = Database::connect(null);
$server->exec("DROP DATABASE IF EXISTS `$database`");
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = Database::connect($database);
Database::useConnection($pdo);
Migrator::run($pdo);
Seeder::base();
Seeder::demo();
$admin = Database::fetch("SELECT * FROM users WHERE username = 'admin'");
$opening = $workers * $per + 50;
StockService::saveItem(['name' => 'Load test flour', 'unit' => 'piece', 'low_threshold' => 1, 'is_perishable' => false, 'opening_quantity' => $opening], null, $admin);
$stockId = (int) Database::value("SELECT id FROM stock_items WHERE name = 'Load test flour'");

$php = PHP_BINARY;
$startAt = microtime(true) + 3.0;
$procs = [];
for ($w = 0; $w < $workers; $w++) {
    $env = getenv() + ['DB_DATABASE' => $database, 'LOAD_START' => (string) $startAt];
    $env['LOAD_START'] = (string) $startAt;
    $env['DB_DATABASE'] = $database;
    $p = proc_open([$php, __FILE__, '--worker=' . $w, '--per=' . $per], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $procs[] = [$p, $pipes];
}
$numbers = [];
$errors = [];
$times = [];
foreach ($procs as [$p, $pipes]) {
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    $data = json_decode(trim((string) $out), true);
    if (!is_array($data)) { $errors[] = 'worker crashed: ' . substr(trim($err . $out), 0, 200); continue; }
    $numbers = array_merge($numbers, $data['numbers']);
    $errors = array_merge($errors, $data['errors']);
    $times = array_merge($times, $data['times']);
}
$elapsed = microtime(true) - $startAt;
sort($times);
$p95 = $times ? $times[(int) floor(count($times) * 0.95)] : 0;
$expected = $workers * $per;
$unique = count(array_unique($numbers));
$balance = StockService::balance($stockId);
$expectedBalance = ($opening - $expected) * 1000;

printf("Workers: %d x %d  | orders placed: %d/%d | elapsed %.1fs | %.1f orders/s | slowest 5%% over %.0f ms\n",
    $workers, $per, count($numbers), $expected, $elapsed, count($numbers) / max(0.001, $elapsed), $p95 * 1000);
$ok = true;
$report = function (string $label, bool $pass) use (&$ok): void { echo ($pass ? '  PASS  ' : '  FAIL  ') . $label . "\n"; $ok = $ok && $pass; };
$report('every order got a unique number (' . $unique . ' of ' . count($numbers) . ')', $unique === count($numbers));
$report('all orders were placed', count($numbers) === $expected);
$report('stock ledger lost no update (balance ' . $balance . ', expected ' . $expectedBalance . ')', $balance === $expectedBalance);
$report('no errors from the database', $errors === []);
foreach (array_slice(array_unique($errors), 0, 5) as $e) { echo "      $e\n"; }

$server->exec("DROP DATABASE IF EXISTS `$database`");
exit($ok ? 0 : 1);
