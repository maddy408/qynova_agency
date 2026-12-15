#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 7: the transaction-wise ledger (LedgerService::transactionLedger())
 * - every number below is hand-computed against the exact fixture seeded
 * here, not just "does it run without crashing."
 *
 * Fixture:
 *   Kumar:   Doc B, 2020-01-01, principal 40000, profit 0, due_date
 *            2020-02-01 (long overdue, nothing ever collected against it)
 *   Lakshmi: Doc A, 2026-01-01, principal 100000, profit 10000, no due
 *            date - two partial collections:
 *              2026-01-10: principal 20000, profit 2000
 *              2026-01-20: principal 30000, profit 0
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BankAccountRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\CollectionRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BusinessException;
use App\Services\CollectionService;
use App\Services\CustomerService;
use App\Services\FinanceService;
use App\Services\LedgerService;

$dbPath = sys_get_temp_dir() . '/rfms_phase17_ledger_' . bin2hex(random_bytes(4)) . '.sqlite';
$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$users = new UserRepository($connection);
$auth = new AuthService($users, 'test-secret');
$admin = $auth->createFirstAdmin('owner', 'Secret123!', 'Owner Admin');
$performedBy = $admin['id'];

$customerRepo = new CustomerRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$cashRepo = new CashTransactionRepository($connection);
$financeRepo = new FinanceDocumentRepository($connection);
$collectionRepo = new CollectionRepository($connection);
$ledgerRepo = new LedgerRepository($connection);

$customers = new CustomerService($customerRepo);
$finance = new FinanceService($connection, $financeRepo, $customerRepo, $bankRepo, $ledgerRepo);
$collections = new CollectionService($connection, $collectionRepo, $financeRepo, $bankRepo, $cashRepo, $ledgerRepo);
$ledger = new LedgerService($ledgerRepo, $connection);

$kumar = $customers->create('Kumar', '9000000002', null, 'Trichy', 'TN', null);
$lakshmi = $customers->create('Lakshmi', '9000000003', null, 'Madurai', 'TN', null);

$docB = $finance->create($kumar['id'], null, null, '40000', '0', 'manual', '2020-01-01', '2020-02-01', 'cash', null, null, null, null, null);
$docA = $finance->create($lakshmi['id'], null, null, '100000', '10000', 'manual', '2026-01-01', null, 'cash', null, null, null, null, null);
$collections->record($docA['id'], '2026-01-10', '20000', '2000', 'cash', null, null, null, $performedBy, 'First partial');
$collections->record($docA['id'], '2026-01-20', '30000', '0', 'cash', null, null, null, $performedBy, 'Second partial');

// --- full feed, no filters ---
$full = $ledger->transactionLedger(null, null, null);
assertTrue(count($full['entries']) === 4, 'Full feed has all 4 transactions (2 distributions + 2 collections)');

$e = $full['entries'];
assertTrue($e[0]['date'] === '2020-01-01' && $e[0]['transaction_type'] === 'Distribution' && $e[0]['customer_name'] === 'Kumar', 'Entry 0 is Kumar\'s distribution, chronologically first');
assertTrue($e[0]['distributed_amount'] === '40000.00' && $e[0]['pending_amount'] === '40000.00', 'Kumar\'s distribution shows full amount as both distributed and pending');
assertTrue($e[0]['balance'] === '40000.00', 'Kumar\'s running balance after his own distribution is 40000');

assertTrue($e[1]['date'] === '2026-01-01' && $e[1]['transaction_type'] === 'Distribution' && $e[1]['customer_name'] === 'Lakshmi', 'Entry 1 is Lakshmi\'s distribution');
assertTrue($e[1]['distributed_amount'] === '100000.00' && $e[1]['profit_amount'] === '10000.00' && $e[1]['pending_amount'] === '110000.00', 'Lakshmi\'s distribution: distributed 100000, profit 10000, pending 110000 (both, nothing collected yet)');
assertTrue($e[1]['balance'] === '110000.00', 'Lakshmi\'s running balance after her distribution is 110000 (independent of Kumar\'s)');

assertTrue($e[2]['date'] === '2026-01-10' && $e[2]['transaction_type'] === 'Collection', 'Entry 2 is the first collection');
assertTrue($e[2]['collection_amount'] === '22000.00' && $e[2]['profit_amount'] === '2000.00', 'First collection: 22000 total (20000 principal + 2000 profit), profit portion 2000');
assertTrue($e[2]['pending_amount'] === '88000.00', 'Pending after first collection: (100000-20000)+(10000-2000) = 88000');
assertTrue($e[2]['balance'] === '88000.00', 'Lakshmi\'s balance after first collection: 110000 - 22000 = 88000');

assertTrue($e[3]['date'] === '2026-01-20' && $e[3]['collection_amount'] === '30000.00' && $e[3]['profit_amount'] === '0.00', 'Second collection: 30000 total, 0 profit portion');
assertTrue($e[3]['pending_amount'] === '58000.00', 'Pending after second collection: (100000-50000)+(10000-2000) = 58000');
assertTrue($e[3]['balance'] === '58000.00', 'Lakshmi\'s final balance: 88000 - 30000 = 58000');

// --- top summary ---
assertTrue($full['summary']['total_distributed'] === '140000.00', 'Summary: total distributed = 40000 + 100000');
assertTrue($full['summary']['total_collected'] === '52000.00', 'Summary: total collected = 22000 + 30000');
assertTrue($full['summary']['total_profit'] === '2000.00', 'Summary: total profit (collected) = 2000 + 0');
assertTrue($full['summary']['total_outstanding'] === '98000.00', 'Summary: total outstanding = Lakshmi 58000 + Kumar 40000');
assertTrue($full['summary']['total_pending'] === '40000.00', 'Summary: total pending (overdue-only) = only Kumar\'s document, which is overdue');

// --- daily totals ---
$daily = $full['daily_totals'];
assertTrue(count($daily) === 4, 'Daily totals has one row per distinct date');
assertTrue($daily[0]['date'] === '2020-01-01' && $daily[0]['distributed'] === '40000.00' && $daily[0]['pending'] === '40000.00', 'Daily total for 2020-01-01: distributed 40000, net pending 40000 (nothing collected that day)');
assertTrue($daily[2]['date'] === '2026-01-10' && $daily[2]['collection'] === '22000.00' && $daily[2]['pending'] === '-22000.00', 'Daily total for 2026-01-10: collection 22000, net pending -22000 (a collection-only day reduces net pending)');

// --- customer-filtered ledger ---
$lakshmiLedger = $ledger->transactionLedger($lakshmi['id'], null, null);
assertTrue(count($lakshmiLedger['entries']) === 3, 'Customer-filtered ledger for Lakshmi shows only her 3 transactions');
assertTrue($lakshmiLedger['customer_summary']['customer_name'] === 'Lakshmi', 'Customer summary resolves the correct name');
assertTrue($lakshmiLedger['customer_summary']['total_distributed'] === '100000.00', 'Lakshmi\'s customer summary: total distributed');
assertTrue($lakshmiLedger['customer_summary']['total_collected'] === '52000.00', 'Lakshmi\'s customer summary: total collected');
assertTrue($lakshmiLedger['customer_summary']['total_profit'] === '2000.00', 'Lakshmi\'s customer summary: total profit collected');
assertTrue($lakshmiLedger['customer_summary']['outstanding'] === '58000.00', 'Lakshmi\'s customer summary: outstanding');
assertTrue($lakshmiLedger['customer_summary']['pending_collection'] === '0.00', 'Lakshmi\'s customer summary: pending is 0 (her document has no due_date, nothing overdue)');

$kumarLedger = $ledger->transactionLedger($kumar['id'], null, null);
assertTrue(count($kumarLedger['entries']) === 1, 'Customer-filtered ledger for Kumar shows only his 1 transaction');
assertTrue($kumarLedger['customer_summary']['pending_collection'] === '40000.00', 'Kumar\'s customer summary: pending collection = his whole overdue balance');
assertTrue($kumarLedger['customer_summary']['outstanding'] === '40000.00', 'Kumar\'s customer summary: outstanding = pending here, since nothing was ever collected');

// --- date-range filtering: pending_amount must still reflect the TRUE
// collected-so-far even when earlier collections fall outside the
// displayed range ---
$janTenOnward = $ledger->transactionLedger($lakshmi['id'], '2026-01-10', '2026-01-10');
assertTrue(count($janTenOnward['entries']) === 1, 'Date-range filter shows only the one collection that day');
assertTrue($janTenOnward['entries'][0]['pending_amount'] === '88000.00', 'Pending amount for a date-filtered row is still correct (88000), unaffected by the distribution being outside the displayed range');

// --- unknown customer ---
try {
    $ledger->transactionLedger('does-not-exist', null, null);
    assertTrue(false, 'An unknown customer_id is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 404, 'An unknown customer_id is rejected');
}

echo "\nAll Phase 17 transaction ledger tests passed.\n";
