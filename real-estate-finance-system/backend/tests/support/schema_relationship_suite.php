<?php

declare(strict_types=1);

use App\Support\Money;
use App\Support\Uuid;

/**
 * The same business-data assertions run against both drivers (called from
 * phase3_smoke_test.php for SQLite and phase4_mysql_smoke_test.php for
 * MySQL) to prove the schema and its constraints behave identically on
 * both, as the master spec requires. Caller is responsible for running
 * migrations and tearing down the database before/after.
 */
function runSchemaRelationshipTests(PDO $pdo): void
{
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $today = gmdate('Y-m-d');

    // --- seeded roles/permissions ---
    $adminRole = $pdo->query("SELECT id FROM roles WHERE name = 'admin'")->fetchColumn();
    $staffRole = $pdo->query("SELECT id FROM roles WHERE name = 'staff'")->fetchColumn();
    assertTrue(is_string($adminRole) && is_string($staffRole), 'Seed migration created admin and staff roles');

    $adminPermissionCount = (int) $pdo->query("SELECT COUNT(*) FROM role_permissions WHERE role_id = '{$adminRole}'")->fetchColumn();
    $totalPermissions = (int) $pdo->query('SELECT COUNT(*) FROM permissions')->fetchColumn();
    assertTrue($adminPermissionCount === $totalPermissions && $totalPermissions > 0, 'admin role has every permission');

    // --- users ---
    $userId = Uuid::v4();
    $pdo->prepare('INSERT INTO users (id, username, password_hash, full_name, role_id, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?)')
        ->execute([$userId, 'owner_' . substr($userId, 0, 8), password_hash('Secret123!', PASSWORD_DEFAULT), 'Owner Admin', $adminRole, $now, $now]);
    assertTrue((int) $pdo->query("SELECT COUNT(*) FROM users WHERE id = '{$userId}'")->fetchColumn() === 1, 'Admin user created and linked to admin role');

    // --- customer -> bank account -> finance document -> collection -> allocation ---
    $customerId = Uuid::v4();
    $pdo->prepare('INSERT INTO customers (id, name, mobile, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$customerId, 'Ramasamy', '9876543210', 'active', $now, $now]);

    $bankId = Uuid::v4();
    $pdo->prepare('INSERT INTO bank_accounts (id, account_name, bank_name, opening_balance, current_balance, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$bankId, 'Bank 1', 'SBI', Money::toMinorUnits('100000'), Money::toMinorUnits('100000'), $now, $now]);

    $financeId = Uuid::v4();
    $principal = Money::toMinorUnits('500000');
    $profit = Money::toMinorUnits('60000');
    $pdo->prepare('INSERT INTO finance_documents (id, customer_id, document_number, principal_amount, profit_amount, profit_type, start_date, bank_account_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$financeId, $customerId, 'FIN-' . substr($financeId, 0, 8), $principal, $profit, 'monthly', $today, $bankId, $now, $now]);
    assertTrue((int) $pdo->query("SELECT principal_amount FROM finance_documents WHERE id = '{$financeId}'")->fetchColumn() === $principal, 'Finance document stores principal as exact integer minor units');

    $collectionId = Uuid::v4();
    $principalCollected = Money::toMinorUnits('50000');
    $profitCollected = Money::toMinorUnits('6000');
    $pdo->prepare('INSERT INTO collections (id, finance_document_id, customer_id, collection_date, principal_collected, profit_collected, payment_method, bank_account_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$collectionId, $financeId, $customerId, $today, $principalCollected, $profitCollected, 'cash', $bankId, $now, $now]);

    $allocationId = Uuid::v4();
    $pdo->prepare('INSERT INTO collection_allocations (id, collection_id, finance_document_id, allocation_type, amount, created_at) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$allocationId, $collectionId, $financeId, 'principal', $principalCollected, $now]);
    assertTrue((int) $pdo->query("SELECT COUNT(*) FROM collection_allocations WHERE collection_id = '{$collectionId}'")->fetchColumn() === 1, 'Collection -> allocation relationship inserts cleanly');

    // --- FK enforcement: a collection against a non-existent finance document must fail ---
    try {
        $pdo->prepare('INSERT INTO collections (id, finance_document_id, customer_id, collection_date, principal_collected, profit_collected, payment_method, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([Uuid::v4(), 'does-not-exist', $customerId, $today, 100, 0, 'cash', $now, $now]);
        assertTrue(false, 'FK violation on collections.finance_document_id is rejected');
    } catch (PDOException) {
        assertTrue(true, 'FK violation on collections.finance_document_id is rejected');
    }

    // --- cascade delete: collection_allocations are removed when their collection is deleted ---
    $pdo->prepare('DELETE FROM collections WHERE id = ?')->execute([$collectionId]);
    assertTrue((int) $pdo->query("SELECT COUNT(*) FROM collection_allocations WHERE collection_id = '{$collectionId}'")->fetchColumn() === 0, 'Deleting a collection cascades to its allocations');

    // --- soft delete: customers table keeps the row, just sets deleted_at ---
    $pdo->prepare('UPDATE customers SET deleted_at = ? WHERE id = ?')->execute([$now, $customerId]);
    assertTrue((int) $pdo->query("SELECT COUNT(*) FROM customers WHERE id = '{$customerId}'")->fetchColumn() === 1, 'Soft-deleted customer row still exists (not hard-deleted)');
    assertTrue($pdo->query("SELECT deleted_at FROM customers WHERE id = '{$customerId}'")->fetchColumn() === $now, 'deleted_at is set on soft delete');

    // --- land workflow: land -> rate offers -> seller -> buyer -> land sale -> payment ---
    $landId = Uuid::v4();
    $centHundredths = 250; // 2.50 cent
    $ratePerCent = Money::toMinorUnits('50000');
    $totalValue = intdiv($centHundredths * $ratePerCent, 100);
    $pdo->prepare('INSERT INTO lands (id, land_name, total_cent_hundredths, rate_per_cent, total_land_value, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$landId, 'North Field', $centHundredths, $ratePerCent, $totalValue, 'available', $now, $now]);
    assertTrue((int) $pdo->query("SELECT total_land_value FROM lands WHERE id = '{$landId}'")->fetchColumn() === $totalValue, 'Land total_land_value = cent x rate_per_cent, computed in integer arithmetic');

    $sellerId = Uuid::v4();
    $pdo->prepare('INSERT INTO sellers (id, land_id, seller_name, expected_amount, purchase_rate, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$sellerId, $landId, 'Original Owner', $totalValue, $ratePerCent, $now, $now]);

    $buyerId = Uuid::v4();
    $offerAmount = Money::toMinorUnits('150000');
    $pdo->prepare('INSERT INTO buyers (id, land_id, buyer_name, offer_amount, advance, balance, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$buyerId, $landId, 'Prospective Buyer', $offerAmount, 0, $offerAmount, $now, $now]);

    $saleId = Uuid::v4();
    $pdo->prepare('INSERT INTO land_sales (id, land_id, seller_id, buyer_id, sale_amount, sale_date, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$saleId, $landId, $sellerId, $buyerId, $offerAmount, $today, $now, $now]);

    $paymentId = Uuid::v4();
    $advance = Money::toMinorUnits('50000');
    $pdo->prepare('INSERT INTO land_sale_payments (id, land_sale_id, payment_type, amount, payment_date, payment_method, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$paymentId, $saleId, 'advance', $advance, $today, 'bank', $now]);
    assertTrue((int) $pdo->query("SELECT COUNT(*) FROM land_sale_payments WHERE land_sale_id = '{$saleId}'")->fetchColumn() === 1, 'Full land sale workflow (land -> seller -> buyer -> sale -> payment) inserts cleanly');

    $pdo->prepare('UPDATE lands SET status = ? WHERE id = ?')->execute(['sold', $landId]);
    assertTrue($pdo->query("SELECT status FROM lands WHERE id = '{$landId}'")->fetchColumn() === 'sold', 'Land status updates to sold; row is preserved, not deleted');
}
