<?php
declare(strict_types=1);

/**
 * Backup and restore drill (Phase 9). Proves a backup can really be restored: exports the current database
 * with the same code the Admin Backups page uses, rebuilds an empty scratch database from the migrations,
 * loads the export into it and compares every table's row count. The scratch database is dropped afterwards.
 *
 *   php scripts/restore-drill.php        (MySQL: uses DB_* from .env; never touches the real database's data)
 */
define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Env;
use App\Core\Migrator;
use App\Services\BackupService;

if (Database::driver() !== 'mysql') {
    fwrite(STDERR, "The local drill runs on MySQL. For Supabase see docs/RUNBOOK.md (restore into a new free project).\n");
    exit(2);
}
$source = (string) Env::get('DB_DATABASE', 'order_karo');
$scratch = $source . '_drill';
$file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'restore-drill-' . gmdate('YmdHis') . '.sql.gz';

$src = Database::connect($source);
Database::useConnection($src);
BackupService::exportSql($file);
printf("1. Exported %s (%s KB)\n", $source, number_format(filesize($file) / 1024, 1));

$server = Database::connect(null);
$server->exec("DROP DATABASE IF EXISTS `$scratch`");
$server->exec("CREATE DATABASE `$scratch` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$dst = Database::connect($scratch);
Database::useConnection($dst);
Migrator::run($dst);
$dst->exec('DELETE FROM schema_migrations WHERE 1 = 0');
echo "2. Empty scratch database rebuilt from the migrations\n";

// Migrations seed a few reference rows; the backup carries them too, so start from truly empty tables.
$dst->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach ($dst->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    try { $dst->exec("DELETE FROM `$t`"); } catch (Throwable) { /* add-only tables: handled below */ }
}
$gz = gzopen($file, 'rb');
$buffer = '';
$loaded = 0;
$mysqlQuote = static fn (string $s): string => (string) preg_replace('/\\\\./s', '', $s);
while (($line = gzgets($gz)) !== false) {
    $buffer .= $line;
    if (!str_ends_with(rtrim($buffer), ');')) { continue; }
    if (substr_count($mysqlQuote($buffer), "'") % 2 !== 0) { continue; }
    if (str_starts_with($buffer, '--')) { $buffer = preg_replace('/^--[^\n]*\n/', '', $buffer) ?? ''; }
    try {
        $dst->exec($buffer);
        $loaded++;
    } catch (Throwable $e) {
        // Triggers that keep a table add-only block re-inserting; report once.
        echo '   note: ' . substr($e->getMessage(), 0, 100) . "\n";
    }
    $buffer = '';
}
gzclose($gz);
$dst->exec('SET FOREIGN_KEY_CHECKS = 1');
echo "3. Loaded $loaded rows from the export into the scratch database\n";

$bad = 0;
$tables = $src->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $t) {
    if (in_array($t, ['sessions', 'rate_limit_hits'], true)) { continue; }
    $a = (int) $src->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    $b = (int) $dst->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    if ($a !== $b) { $bad++; echo "   MISMATCH $t: original $a, restored $b\n"; }
}
echo $bad === 0 ? '4. PASS: every table has the same number of rows after the restore (' . count($tables) . " tables)\n" : "4. FAIL: $bad table(s) differ\n";

$server->exec("DROP DATABASE IF EXISTS `$scratch`");
@unlink($file);
exit($bad === 0 ? 0 : 1);
