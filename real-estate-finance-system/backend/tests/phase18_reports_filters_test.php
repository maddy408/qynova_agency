#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Phase 8: Reports' new customer-ID / payment-method filters, the
 * shared Report Summary block, and the daily_summary report type's
 * Grand Total row - every number hand-computed against the fixture
 * below, not just "does it run."
 *
 * Fixture (deliberately the same shape as Phase 17's ledger fixture, so
 * the Report Summary here can be cross-checked against numbers already
 * proven correct there):
 *   Kumar:   Doc B, 2020-01-01, principal 40000, profit 0, CASH,
 *            due_date 2020-02-01 (overdue, nothing ever collected)
 *   Lakshmi: Doc A, 2026-01-01, principal 100000, profit 10000, BANK,
 *            no due date - two partial collections (both bank):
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
use App\Services\BankAccountService;
use App\Services\BusinessException;
use App\Services\CollectionService;
use App\Services\CustomerService;
use App\Services\FinanceService;
use App\Services\LedgerService;
use App\Services\ReportService;

$dbPath = sys_get_temp_dir() . '/rfms_phase18_reports_' . bin2hex(random_bytes(4)) . '.sqlite';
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
$banks = new BankAccountService($connection, $bankRepo, $ledgerRepo);
$finance = new FinanceService($connection, $financeRepo, $customerRepo, $bankRepo, $ledgerRepo);
$collections = new CollectionService($connection, $collectionRepo, $financeRepo, $bankRepo, $cashRepo, $ledgerRepo);
$ledger = new LedgerService($ledgerRepo, $connection);
$reports = new ReportService($connection, $ledger);

$kumar = $customers->create('Kumar', '9000000002', null, 'Trichy', 'TN', null);
$lakshmi = $customers->create('Lakshmi', '9000000003', null, 'Madurai', 'TN', null);
$bank = $banks->create('Phase18 Test Bank', null, null, null, '0');

$docB = $finance->create($kumar['id'], null, null, '40000', '0', 'manual', '2020-01-01', '2020-02-01', 'cash', null, null, null, null, null);
$docA = $finance->create($lakshmi['id'], null, null, '100000', '10000', 'manual', '2026-01-01', null, 'bank', $bank['id'], null, null, null, null);
$collections->record($docA['id'], '2026-01-10', '20000', '2000', 'bank', $bank['id'], null, null, $performedBy, 'First partial');
$collections->record($docA['id'], '2026-01-20', '30000', '0', 'bank', $bank['id'], null, null, $performedBy, 'Second partial');

// --- Report Summary block (new on every finance report type) ---
$principal = $reports->run('finance', 'principal', null, null);
assertTrue(isset($principal['summary']), 'Finance report now carries a summary block');
assertTrue($principal['summary']['total_distributed'] === '140000.00', 'Summary: total distributed = 40000 + 100000');
assertTrue($principal['summary']['total_collected'] === '52000.00', 'Summary: total collected = 22000 + 30000');
assertTrue($principal['summary']['total_profit'] === '2000.00', 'Summary: total profit (collected) matches');
assertTrue($principal['summary']['total_outstanding'] === '98000.00', 'Summary: total outstanding matches the ledger\'s own figure (cross-checked against Phase 17)');
assertTrue($principal['summary']['total_pending'] === '40000.00', 'Summary: total pending (overdue-only) matches the ledger\'s own figure');

// --- customer_id filter ---
$lakshmiOnly = $reports->run('finance', 'principal', null, null, $lakshmi['id']);
assertTrue(count($lakshmiOnly['rows']) === 1 && $lakshmiOnly['rows'][0][1] === 'Lakshmi', 'customer_id filter: finance report shows only Lakshmi\'s document');
assertTrue($lakshmiOnly['summary']['total_distributed'] === '100000.00', 'customer_id filter: summary is ALSO scoped to just that customer');

$kumarOnly = $reports->run('finance', 'principal', null, null, $kumar['id']);
assertTrue(count($kumarOnly['rows']) === 1 && $kumarOnly['rows'][0][1] === 'Kumar', 'customer_id filter: finance report shows only Kumar\'s document');

// --- payment_method filter ---
$cashOnly = $reports->run('finance', 'document_wise', null, null, null, 'cash');
assertTrue(count($cashOnly['rows']) === 1 && $cashOnly['rows'][0][1] === 'Kumar', 'payment_method filter: only Kumar\'s cash-funded document shows under "cash"');

$bankOnly = $reports->run('finance', 'document_wise', null, null, null, 'bank');
assertTrue(count($bankOnly['rows']) === 1 && $bankOnly['rows'][0][1] === 'Lakshmi', 'payment_method filter: only Lakshmi\'s bank-funded document shows under "bank"');

$collectionsCashOnly = $reports->run('collections', 'date_wise', null, null, null, 'cash');
assertTrue(count($collectionsCashOnly['rows']) === 0, 'payment_method filter also applies to collection reports (no cash collections were ever recorded)');
$collectionsBankOnly = $reports->run('collections', 'date_wise', null, null, null, 'bank');
assertTrue(count($collectionsBankOnly['rows']) === 2, 'payment_method filter on collections: both bank collections show under "bank"');

$collectionsForKumar = $reports->run('collections', 'date_wise', null, null, $kumar['id']);
assertTrue(count($collectionsForKumar['rows']) === 0, 'customer_id filter on collections: Kumar has none (nothing was ever collected against his document)');

// --- daily_summary: the Date-wise breakdown with a Grand Total row ---
$daily = $reports->run('finance', 'daily_summary', null, null);
assertTrue($daily['headers'] === ['Date', 'Distributed', 'Collection', 'Profit', 'Pending'], 'daily_summary: correct headers');
assertTrue(count($daily['rows']) === 5, 'daily_summary: 4 distinct dates + 1 Grand Total row');

$row0 = $daily['rows'][0];
assertTrue($row0[0] === '2020-01-01' && $row0[1] === '40000.00' && $row0[2] === '0.00' && $row0[4] === '40000.00', 'daily_summary: 2020-01-01 row (Kumar\'s distribution, nothing collected that day)');

// Profit here is profit ACTUALLY COLLECTED (the same cash-basis
// definition used everywhere else - Phase 4's Dashboard, Phase 7's
// Ledger), not the billed profit_amount on the loan - so a distribution
// day shows 0 profit even though this document's billed profit is
// 10000, since none of it has been collected yet.
$row1 = $daily['rows'][1];
assertTrue($row1[0] === '2026-01-01' && $row1[1] === '100000.00' && $row1[3] === '0.00', 'daily_summary: 2026-01-01 row (Lakshmi\'s distribution, 0 profit collected that day despite 10000 billed)');

$row2 = $daily['rows'][2];
assertTrue($row2[0] === '2026-01-10' && $row2[2] === '22000.00' && $row2[4] === '-22000.00', 'daily_summary: 2026-01-10 row (first collection, net pending negative)');

$grandTotalRow = $daily['rows'][4];
assertTrue($grandTotalRow[0] === 'GRAND TOTAL', 'daily_summary: last row is the Grand Total row');
assertTrue($grandTotalRow[1] === '140000.00' && $grandTotalRow[2] === '52000.00' && $grandTotalRow[3] === '2000.00', 'daily_summary: Grand Total sums match the overall totals (140000 distributed, 52000 collected, 2000 profit)');
assertTrue($grandTotalRow[4] === '88000.00', 'daily_summary: Grand Total net pending = 140000 - 52000 = 88000');

// --- daily_summary respects the customer_id filter too ---
$dailyForLakshmi = $reports->run('finance', 'daily_summary', null, null, $lakshmi['id']);
assertTrue(count($dailyForLakshmi['rows']) === 4, 'daily_summary + customer_id: only Lakshmi\'s 3 dates + Grand Total');
$lakshmiGrandTotal = $dailyForLakshmi['rows'][3];
assertTrue($lakshmiGrandTotal[1] === '100000.00' && $lakshmiGrandTotal[2] === '52000.00', 'daily_summary + customer_id: Grand Total scoped to just Lakshmi');

// --- unknown report type still rejected cleanly ---
try {
    $reports->run('finance', 'not_a_real_type', null, null);
    assertTrue(false, 'An unknown finance report type is still rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An unknown finance report type is still rejected');
}

// --- export still works for the new type ---
$exportResult = $reports->export('finance', 'daily_summary', null, null);
assertTrue(is_file($exportResult['path']) && filesize($exportResult['path']) > 0, 'daily_summary export produces a real non-empty .xlsx file');
@unlink($exportResult['path']);

echo "\nAll Phase 18 reports filter/summary tests passed.\n";
