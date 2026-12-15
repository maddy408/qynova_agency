#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BankAccountRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\LedgerRepository;
use App\Services\BusinessException;
use App\Services\CustomerService;
use App\Services\FinanceService;
use App\Services\LedgerService;
use App\Services\ReportService;

// Covers the loan_type selector (document/gold/interest), the Auto
// (tenure-days) vs Custom due-date modes, the due_date >= start_date
// bug fix, the overdue computation on decorate(), the update() endpoint
// for non-financial fields, and the new "overdue" finance report type.
$mysqlHost = getenv('MYSQL_HOST');
$dbPath = sys_get_temp_dir() . '/rfms_phase15_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$mysqlDatabase = 'rfms_phase15_smoke_' . bin2hex(random_bytes(4));

if ($mysqlHost) {
    $mysqlPort = (int) (getenv('MYSQL_PORT') ?: 3306);
    $mysqlUser = getenv('MYSQL_USERNAME') ?: 'root';
    $mysqlPass = getenv('MYSQL_PASSWORD') ?: '';

    $mysqlAdminPdo = new PDO("mysql:host={$mysqlHost};port={$mysqlPort};charset=utf8mb4", $mysqlUser, $mysqlPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $mysqlAdminPdo->exec("CREATE DATABASE `{$mysqlDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $connection = ConnectionFactory::fromConfig([
        'mode' => 'online',
        'sqlite' => [],
        'mysql' => ['host' => $mysqlHost, 'port' => $mysqlPort, 'database' => $mysqlDatabase, 'username' => $mysqlUser, 'password' => $mysqlPass, 'charset' => 'utf8mb4'],
    ]);
    echo "Running against MySQL ({$mysqlDatabase})\n";
} else {
    $connection = ConnectionFactory::fromConfig([
        'mode' => 'offline',
        'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
        'mysql' => [],
    ]);
    echo "Running against SQLite\n";
}

(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$customerRepo = new CustomerRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$financeRepo = new FinanceDocumentRepository($connection);
$ledgerRepo = new LedgerRepository($connection);

$customers = new CustomerService($customerRepo);
$finance = new FinanceService($connection, $financeRepo, $customerRepo, $bankRepo, $ledgerRepo);
$reports = new ReportService($connection, new LedgerService($ledgerRepo, $connection));

$customer = $customers->create('Lakshmi', '9876500000', null, 'South Street', 'Madurai', null);

// --- loan_type validation ---
try {
    $finance->create($customer['id'], null, null, '1000', '0', 'manual', '2026-01-01', null, 'cash', null, null, null, null, null, 'bitcoin');
    assertTrue(false, 'An unknown loan_type is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An unknown loan_type is rejected');
}

// --- gold loan: weight required ---
try {
    $finance->create($customer['id'], null, null, '1000', '0', 'manual', '2026-01-01', null, 'cash', null, null, null, null, null, 'gold');
    assertTrue(false, 'Gold loan without a weight is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Gold loan without a weight is rejected');
}

// --- gold loan: valid ---
$goldDoc = $finance->create(
    $customer['id'], null, null, '50000', '5000', 'manual', '2026-01-01', null, 'cash', null, null, null, null, null,
    'gold', 'Gold chain', '12.50', '22K',
);
assertTrue($goldDoc['loan_type'] === 'gold', 'Gold loan stores loan_type=gold');
assertTrue($goldDoc['gold_weight_grams'] === '12.50', 'Gold loan stores weight as a decimal grams string');
assertTrue($goldDoc['gold_item_description'] === 'Gold chain', 'Gold loan stores item description');
assertTrue($goldDoc['patta_number'] === null, 'Gold loan never stores a patta number');

// --- interest loan: no document/gold fields leak in ---
$interestDoc = $finance->create(
    $customer['id'], 'SHOULD-BE-IGNORED', 'SHOULD-BE-IGNORED', '20000', '2000', 'manual', '2026-01-01', null, 'cash', null, null, null, null, null,
    'interest',
);
assertTrue($interestDoc['loan_type'] === 'interest', 'Interest loan stores loan_type=interest');
assertTrue($interestDoc['patta_number'] === null, 'Interest loan never stores a patta number even if one was sent');
assertTrue($interestDoc['gold_weight_grams'] === null, 'Interest loan has no gold weight');

// --- due_date bug fix: a custom due_date before start_date is rejected ---
try {
    $finance->create($customer['id'], null, null, '1000', '0', 'manual', '2026-03-01', '2026-02-01', 'cash', null, null, null, null, null);
    assertTrue(false, 'A due_date earlier than start_date is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'A due_date earlier than start_date is rejected');
}

// --- due_date Auto mode: computed from tenure_days ---
// Start dates below are always far enough in the future to stay
// non-overdue no matter when this test actually runs.
$autoDoc = $finance->create(
    $customer['id'], 'PATTA-AUTO', 'SURVEY-AUTO', '10000', '0', 'manual', '2099-01-01', null, 'cash', null, null, null, null, null,
    'document', null, null, null, 30,
);
assertTrue($autoDoc['due_date'] === '2099-01-31', 'Auto due-date mode computes start_date + tenure_days');

// --- due_date Custom mode: explicit date wins when no tenure given ---
$customDoc = $finance->create(
    $customer['id'], 'PATTA-CUSTOM', 'SURVEY-CUSTOM', '10000', '0', 'manual', '2099-01-01', '2099-06-01', 'cash', null, null, null, null, null,
);
assertTrue($customDoc['due_date'] === '2099-06-01', 'Custom due-date mode keeps the explicit date');

// --- overdue computation: a document whose due_date is in the past with outstanding balance ---
$overdueDoc = $finance->create(
    $customer['id'], 'PATTA-OVERDUE', 'SURVEY-OVERDUE', '10000', '0', 'manual', '2020-01-01', '2020-02-01', 'cash', null, null, null, null, null,
);
assertTrue($overdueDoc['is_overdue'] === true, 'A past due_date with outstanding balance is overdue');
assertTrue($overdueDoc['overdue_days'] > 0, 'overdue_days is a positive number');

// A document with no due_date at all is never overdue.
assertTrue($interestDoc['is_overdue'] === false, 'A document with no due_date is never overdue');

// --- update(): due_date / tenure / descriptive fields ---
$updated = $finance->update($customDoc['id'], null, 45, null, null, null, null, null, 'updated narration', 'updated remarks');
assertTrue($updated['due_date'] === '2099-02-15', 'update() with tenure_days recomputes due_date from start_date');
assertTrue($updated['narration'] === 'updated narration', 'update() persists narration');

try {
    $finance->update($customDoc['id'], '2025-01-01', null, null, null, null, null, null, null, null);
    assertTrue(false, 'update() rejects a due_date earlier than start_date');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'update() rejects a due_date earlier than start_date');
}

$goldUpdated = $finance->update($goldDoc['id'], null, null, null, null, 'Gold chain v2', '15.00', '20K', null, null);
assertTrue($goldUpdated['gold_weight_grams'] === '15.00', 'update() can correct a gold loan\'s weight');

try {
    $finance->update($goldDoc['id'], null, null, null, null, null, null, null, null, null);
    assertTrue(false, 'update() on a gold loan still requires a weight');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'update() on a gold loan still requires a weight');
}

try {
    $finance->update('does-not-exist', null, null, null, null, null, null, null, null, null);
    assertTrue(false, 'update() against a missing document is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 404, 'update() against a missing document is rejected');
}

// --- overdue report type ---
$report = $reports->run('finance', 'overdue', null, null);
assertTrue(in_array('Days Overdue', $report['headers'], true), 'Overdue report has a Days Overdue column');
$overdueRows = array_filter($report['rows'], fn ($r) => $r[0] === $overdueDoc['document_number']);
assertTrue(count($overdueRows) === 1, 'Overdue report includes the overdue document');
$nonOverdueRows = array_filter($report['rows'], fn ($r) => $r[0] === $autoDoc['document_number']);
assertTrue(count($nonOverdueRows) === 0, 'Overdue report excludes a document whose due date has not passed');

echo "\nAll Phase 15 loan type & due date smoke tests passed.\n";
