<?php
/**
 * FEMS v14: Missing schema pieces.
 *  - product_prices: used by ProductPrice model (pricing, unit registration,
 *    orders) but never created by an earlier migration.
 *  - auth_attempts: failed login / OTP attempts for brute-force protection.
 *  - orders: granted_quantity, expected_delivery_date, parent_order_id, client_confirmed_at.
 *  - audit_logs.user_id: nullable, ON DELETE SET NULL (users with history can be deleted).
 *
 * Idempotent. Run: php database/migrate_v14.php
 */
require_once __DIR__ . '/../config/bootstrap.php';
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Migrations can only be run from the command line.'); }

$pdo = Database::getConnection();

echo "FEMS v14 Migration — product_prices, auth_attempts\n";

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS product_prices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type VARCHAR(50) NOT NULL,
        capacity VARCHAR(10) NOT NULL,
        price DECIMAL(10,2) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_product_type_capacity (type, capacity)
    )"
);
echo "  OK: product_prices\n";

$pdo->exec(
    "CREATE TABLE IF NOT EXISTS auth_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        bucket VARCHAR(40) NOT NULL,
        identifier CHAR(64) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_auth_attempts_lookup (bucket, identifier, created_at)
    )"
);
echo "  OK: auth_attempts\n";

// orders: columns written by Order model / OrderController (partial grants,
// delivery scheduling, client delivery confirmation) but never created.
$orderCols = $pdo->query("SHOW COLUMNS FROM orders")->fetchAll(PDO::FETCH_COLUMN);
$wanted = [
    'granted_quantity'       => 'INT NULL',
    'expected_delivery_date' => 'DATE NULL',
    'parent_order_id'        => 'INT NULL',
    'client_confirmed_at'    => 'TIMESTAMP NULL',
];
foreach ($wanted as $col => $def) {
    if (!in_array($col, $orderCols, true)) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN `$col` $def");
        echo "  OK: orders.$col\n";
    } else {
        echo "  Skip: orders.$col exists\n";
    }
}

// audit_logs.user_id came from schema.sql as NOT NULL with a RESTRICT foreign key,
// which blocks deleting any user that has activity history. Make it nullable and
// SET NULL on delete (the log row keeps its label/details).
$fks = $pdo->query(
    "SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs'
       AND COLUMN_NAME = 'user_id' AND REFERENCED_TABLE_NAME = 'users'"
)->fetchAll(PDO::FETCH_COLUMN);
$rule = $pdo->query(
    "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND REFERENCED_TABLE_NAME = 'users'"
)->fetchColumn();
if ($rule !== 'SET NULL') {
    foreach ($fks as $fk) {
        $pdo->exec("ALTER TABLE audit_logs DROP FOREIGN KEY `$fk`");
    }
    $pdo->exec("ALTER TABLE audit_logs MODIFY user_id INT NULL");
    $pdo->exec("ALTER TABLE audit_logs ADD CONSTRAINT fk_audit_logs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL");
    echo "  OK: audit_logs.user_id nullable, ON DELETE SET NULL\n";
} else {
    echo "  Skip: audit_logs.user_id already ON DELETE SET NULL\n";
}

echo "Done.\n";
