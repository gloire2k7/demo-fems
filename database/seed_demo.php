<?php
/**
 * Demo data for local testing. Safe to re-run (skips if already seeded).
 *
 *   php database/seed_demo.php            (or: php database/migrate.php --seed)
 *
 * Creates one account per role, product prices, warehouse stock and a client
 * with a site and installed units (some due for inspection soon).
 * Refuses to run when APP_ENV=production unless --force is given.
 */
require_once __DIR__ . '/../config/bootstrap.php';
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once __DIR__ . '/../Core/Model.php';
require_once __DIR__ . '/../models/Permission.php';

if (env('APP_ENV', 'production') === 'production' && !in_array('--force', $argv, true)) {
    fwrite(STDERR, "Refusing to seed demo data with APP_ENV=production (use --force to override).\n");
    exit(1);
}

$pdo = Database::getConnection();
$perm = new Permission();

$exists = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$exists->execute(['admin@fems.test']);
if ($exists->fetchColumn()) {
    echo "Demo data already present — nothing to do.\n";
    exit(0);
}

$roleId = function (string $name) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT id FROM roles WHERE name = ?');
    $stmt->execute([$name]);
    $id = (int) $stmt->fetchColumn();
    if (!$id) {
        throw new RuntimeException("Role '$name' missing — run database/migrate.php first.");
    }
    return $id;
};

$pdo->beginTransaction();
try {
    // 1. Product prices (RWF)
    $prices = [
        'Water'  => ['6' => 45000, '9' => 55000, '12' => 65000],
        'CO2'    => ['6' => 85000, '9' => 105000, '12' => 125000],
        'Powder' => ['6' => 50000, '9' => 62000, '12' => 75000],
        'Foam'   => ['6' => 60000, '9' => 72000, '12' => 85000],
    ];
    $priceStmt = $pdo->prepare(
        'INSERT INTO product_prices (type, capacity, price) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE price = price'
    );
    foreach ($prices as $type => $caps) {
        foreach ($caps as $cap => $price) {
            $priceStmt->execute([$type, $cap, $price]);
        }
    }

    // 2. Client company + site
    $pdo->prepare(
        'INSERT INTO clients (company_name, contact_person, phone, email, address, gps_lat, gps_lng)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute(['Demo Company Ltd', 'Diane Client', '+250788000111', 'client@fems.test', 'KG 7 Ave, Kigali', -1.9441, 30.0619]);
    $clientId = (int) $pdo->lastInsertId();

    $pdo->prepare('INSERT INTO locations (client_id, location_name, address, gps_lat, gps_lng) VALUES (?, ?, ?, ?, ?)')
        ->execute([$clientId, 'Head Office', 'KG 7 Ave, Kigali', -1.9441, 30.0619]);
    $locationId = (int) $pdo->lastInsertId();

    // 3. Users (one per role)
    $userStmt = $pdo->prepare(
        'INSERT INTO users (name, email, password, role_id, company_id, status, email_verified, must_change_password)
         VALUES (?, ?, ?, ?, ?, \'active\', 1, 0)'
    );
    $accounts = [
        ['Alice Admin',     'admin@fems.test',     'Admin@12345',     'Admin',        null],
        ['Ivan Inspector',  'inspector@fems.test', 'Inspector@12345', 'Inspector',    null],
        ['Diane Client',    'client@fems.test',    'Client@12345',    'Company User', $clientId],
    ];
    $ids = [];
    foreach ($accounts as [$name, $email, $password, $role, $companyId]) {
        $userStmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $roleId($role), $companyId]);
        $ids[$role] = (int) $pdo->lastInsertId();
        $perm->applyRoleDefaults($ids[$role], $role);
    }

    // 4. Extinguishers: warehouse stock + units installed at the client's site
    $extStmt = $pdo->prepare(
        'INSERT INTO fire_extinguishers
            (serial_number, type, capacity, price, status, manufacturing_date, filling_date, expiry_date, client_id, location_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $n = 0;
    $serial = function () use (&$n) {
        return sprintf('FEMS-DEMO-%04d', ++$n);
    };
    $today = new DateTimeImmutable('today');
    foreach (['Water', 'CO2', 'Powder', 'Foam'] as $type) {
        foreach (['6', '9', '12'] as $cap) {
            for ($i = 0; $i < 3; $i++) {
                $extStmt->execute([
                    $serial(), $type, $cap, $prices[$type][$cap], 'filled',
                    $today->modify('-2 months')->format('Y-m-d'),
                    $today->modify('-1 month')->format('Y-m-d'),
                    $today->modify('+11 months')->format('Y-m-d'),
                    null, null,
                ]);
            }
        }
    }
    $installed = [
        ['Powder', '6',  'filled',          '+10 days'],  // due soon
        ['Powder', '9',  'filled',          '+8 months'],
        ['CO2',    '6',  'filled',          '+6 months'],
        ['Water',  '9',  'requires_refill', '+2 months'],
        ['Foam',   '12', 'expired',         '-5 days'],   // overdue
    ];
    foreach ($installed as [$type, $cap, $status, $expiry]) {
        $extStmt->execute([
            $serial(), $type, $cap, $prices[$type][$cap], $status,
            $today->modify('-1 year')->format('Y-m-d'),
            $today->modify('-11 months')->format('Y-m-d'),
            $today->modify($expiry)->format('Y-m-d'),
            $clientId, $locationId,
        ]);
    }

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Seeding failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Demo data created:\n";
echo "  Admin      admin@fems.test      / Admin@12345\n";
echo "  Inspector  inspector@fems.test  / Inspector@12345\n";
echo "  Client     client@fems.test     / Client@12345\n";
echo "  + product prices, " . $n . " extinguishers (36 in stock, 5 at 'Demo Company Ltd')\n";
