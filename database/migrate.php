<?php
/**
 * FEMS database setup / migration runner.
 *
 *   php database/migrate.php              Create the DB if needed, load schema.sql on an
 *                                         empty database, then run every pending migration.
 *   php database/migrate.php --status     Show which migrations have been applied.
 *   php database/migrate.php --seed       ...and afterwards load demo data (database/seed_demo.php).
 *   php database/migrate.php --baseline   For a database that was set up by hand before this
 *                                         runner existed: mark schema + v2..v13 as applied
 *                                         without running them, then run anything newer.
 *
 * Applied migrations are recorded in the `schema_migrations` table, so each one
 * runs exactly once and re-running this script is always safe.
 */
require_once __DIR__ . '/../config/bootstrap.php';
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Migrations can only be run from the command line.'); }

$args = array_slice($argv, 1);
$statusOnly = in_array('--status', $args, true);
$baseline = in_array('--baseline', $args, true);
$seed = in_array('--seed', $args, true);

// Ordered list. Append new migrations at the end — never reorder.
$migrations = [
    'schema.sql',
    'create_reports_table.php',
    'migrate_v2.php',
    'migrate_v3.php',
    'migrate_v4.php',
    'migrate_v5.php',
    'migrate_v6.php',
    'migrate_v7.php',
    'migrate_v8.php',
    'migrate_v9.php',
    'migrate_v10.php',
    'migrate_v11.php',
    'migrate_v12.php',
    'migrate_v13.php',
    'migrate_v14.php',
];
$lastLegacy = 'migrate_v13.php'; // everything up to here predates this runner

function out(string $msg): void { fwrite(STDOUT, $msg . PHP_EOL); }
function fail(string $msg): void { fwrite(STDERR, "\033[31m$msg\033[0m" . PHP_EOL); exit(1); }

// 1. Make sure the database itself exists (useful with a local MySQL install).
$dbName = (string) env('DB_NAME', 'fems_db');
if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
    fail("Invalid DB_NAME '$dbName'.");
}
try {
    $server = new PDO(
        sprintf('mysql:host=%s;port=%s;charset=utf8mb4', env('DB_HOST', '127.0.0.1'), env('DB_PORT', '3306')),
        env('DB_USER', 'root'),
        (string) env('DB_PASS', ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $server->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $server = null;
} catch (PDOException $e) {
    // The user may lack CREATE DATABASE rights but the DB may already exist — carry on.
    out("Note: could not ensure database exists ({$e->getMessage()}).");
}

$pdo = Database::getConnection();

$tableExists = function (string $table) use ($pdo): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $stmt->execute([$table]);
    return (int) $stmt->fetchColumn() > 0;
};

$hadTracking = $tableExists('schema_migrations');
$pdo->exec(
    "CREATE TABLE IF NOT EXISTS schema_migrations (
        migration VARCHAR(100) PRIMARY KEY,
        applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )"
);
$applied = $pdo->query('SELECT migration FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$record = $pdo->prepare('INSERT IGNORE INTO schema_migrations (migration) VALUES (?)');

if ($statusOnly) {
    foreach ($migrations as $m) {
        out(sprintf('  [%s] %s', in_array($m, $applied, true) ? 'x' : ' ', $m));
    }
    exit(0);
}

// 2. Existing hand-made database without tracking: require an explicit decision.
if (!$hadTracking && $tableExists('roles')) {
    if (!$baseline) {
        $pdo->exec('DROP TABLE IF EXISTS schema_migrations');
        fail("This database already has FEMS tables but no migration history.\n"
            . "If it was fully migrated by hand (through migrate_v13), run:\n"
            . "    php database/migrate.php --baseline\n"
            . "to mark those as done and apply only newer migrations.");
    }
    foreach ($migrations as $m) {
        $record->execute([$m]);
        $applied[] = $m;
        if ($m === $lastLegacy) {
            break;
        }
    }
    out("Baselined existing database through $lastLegacy.");
}

// 3. Run pending migrations in order.
$ran = 0;
foreach ($migrations as $m) {
    if (in_array($m, $applied, true)) {
        continue;
    }
    out("→ $m");

    if ($m === 'schema.sql') {
        $sql = file_get_contents(__DIR__ . '/schema.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (preg_split('/;\s*(\r?\n|$)/', $sql) as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
    } else {
        // Each legacy migration declares global helper functions, so run them in
        // separate processes to avoid "cannot redeclare" errors.
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $m) . ' 2>&1';
        exec($cmd, $lines, $code);
        $output = trim(html_entity_decode(strip_tags(implode("\n", str_replace(['</li>', '<li'], ["\n", "\n<li"], $lines)))));
        $lines = [];
        foreach (preg_split('/\R/', $output) as $line) {
            if (trim($line) !== '') {
                out('    ' . trim($line));
            }
        }
        if ($code !== 0 || preg_match('/\bERROR:|Fatal error|Uncaught/', $output)) {
            fail("Migration $m failed — fix the problem above and run this script again.");
        }
    }

    $record->execute([$m]);
    $ran++;
}

out($ran ? "Applied $ran migration(s)." : 'Database is up to date.');

if ($seed) {
    out('→ seed_demo.php');
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/seed_demo.php'), $code);
    if ($code !== 0) {
        fail('Demo seeding failed.');
    }
}
