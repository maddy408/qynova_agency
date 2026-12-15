#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BankAccountRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\CollectionRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\ExpenseEntryRepository;
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\IncomeCategoryRepository;
use App\Repositories\IncomeEntryRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BankAccountService;
use App\Services\BusinessException;
use App\Services\CashService;
use App\Services\CollectionService;
use App\Services\CustomerService;
use App\Services\ExpenseCategoryService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\IncomeCategoryService;
use App\Services\IncomeService;
use App\Services\LedgerService;

// Runs against SQLite by default; set MYSQL_HOST to run against a
// throwaway MySQL database instead, exercising the seq_id-ordered feed
// query path (listByType) as well as the per-reference one.
$mysqlHost = getenv('MYSQL_HOST');
$dbPath = sys_get_temp_dir() . '/rfms_phase11_ledger_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$mysqlDatabase = 'rfms_phase11_ledger_smoke_' . bin2hex(random_bytes(4));
$mysqlAdminPdo = null;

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
$incomeCategoryRepo = new IncomeCategoryRepository($connection);
$incomeEntryRepo = new IncomeEntryRepository($connection);
$expenseCategoryRepo = new ExpenseCategoryRepository($connection);
$expenseEntryRepo = new ExpenseEntryRepository($connection);

$customers = new CustomerService($customerRepo);
$banks = new BankAccountService($connection, $bankRepo, $ledgerRepo);
$cash = new CashService($cashRepo, $ledgerRepo);
$finance = new FinanceService($connection, $financeRepo, $customerRepo, $bankRepo, $ledgerRepo);
$collections = new CollectionService($connection, $collectionRepo, $financeRepo, $bankRepo, $cashRepo, $ledgerRepo);
$incomeCategories = new IncomeCategoryService($incomeCategoryRepo);
$income = new IncomeService($connection, $incomeEntryRepo, $incomeCategoryRepo, $bankRepo, $cashRepo, $ledgerRepo);
$expenseCategories = new ExpenseCategoryService($expenseCategoryRepo);
$expense = new ExpenseService($connection, $expenseEntryRepo, $expenseCategoryRepo, $bankRepo, $cashRepo, $ledgerRepo);
$ledger = new LedgerService($ledgerRepo, $connection);

// --- seed real business activity using the already-built services ---
$customer = $customers->create('Ramasamy', null, null, null, null, null);
$bank = $banks->create('Bank 1', 'Test Bank', null, null, '0');
$financeDoc = $finance->create($customer['id'], null, null, '100000', '10000', 'manual', '2026-01-01', null, 'cash', null, null, null, null, null);
$collections->record($financeDoc['id'], '2026-02-01', '20000', '2000', 'bank', $bank['id'], null, null, $performedBy, 'Installment 1');

$rentCategory = $incomeCategories->create('Rent');
$income->create($rentCategory['id'], '2026-02-10', '5000', 'cash', null, null, null, null, $performedBy);

$officeCategory = $expenseCategories->create('Office Supplies');
$expense->create($officeCategory['id'], '2026-02-12', '2000', 'cash', null, null, null, $performedBy);

// --- invalid ledger type ---
try {
    $ledger->view('not-a-real-type', null, null, null);
    assertTrue(false, 'An unknown ledger type is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An unknown ledger type is rejected');
}

// --- customer ledger: finance issuance (debit) then collection (credit) ---
$customerLedger = $ledger->view('customer', $customer['id'], null, null);
assertTrue(count($customerLedger['entries']) === 2, 'Customer ledger shows the finance issuance and the collection');
assertTrue($customerLedger['total_debit'] === '110000.00', 'Customer ledger total_debit = principal + profit financed (100000 + 10000)');
assertTrue($customerLedger['total_credit'] === '22000.00', 'Customer ledger total_credit = principal + profit collected (20000 + 2000)');
assertTrue($customerLedger['closing_balance'] === '88000.00', 'Customer ledger closing_balance = 110000 - 22000');

// --- principal ledger, scoped to the one finance document ---
$principalLedger = $ledger->view('principal', $financeDoc['id'], null, null);
assertTrue(count($principalLedger['entries']) === 2, 'Principal ledger shows the issuance and the collection');
assertTrue($principalLedger['closing_balance'] === '80000.00', 'Principal ledger closing_balance = 100000 - 20000');

// --- bank ledger, scoped to the one bank account ---
$bankLedger = $ledger->view('bank', $bank['id'], null, null);
assertTrue(count($bankLedger['entries']) === 1, 'Bank ledger shows the one deposit from the collection');
assertTrue($bankLedger['closing_balance'] === '22000.00', 'Bank ledger closing_balance matches the deposit amount');

// --- date filtering: narrowing to February only hides the January finance issuance ---
// but closing_balance still reflects the TRUE cumulative balance, not a
// range-relative one - a real ledger/statement never resets at the filter boundary.
$februaryOnly = $ledger->view('customer', $customer['id'], '2026-02-01', '2026-02-28');
assertTrue(count($februaryOnly['entries']) === 1, 'Date-filtered customer ledger excludes the January finance issuance');
assertTrue($februaryOnly['closing_balance'] === '88000.00', 'Date-filtered closing_balance is still the true cumulative balance, not reset by the filter');

$januaryOnly = $ledger->view('customer', $customer['id'], '2026-01-01', '2026-01-31');
assertTrue(count($januaryOnly['entries']) === 1, 'Date-filtered customer ledger for January shows only the finance issuance');

// --- full-feed view for a single-entry-per-reference type (collection) ---
$collectionLedger = $ledger->view('collection', null, null, null);
assertTrue(count($collectionLedger['entries']) === 1, 'Collection ledger (full feed) shows the one collection recorded');
assertTrue($collectionLedger['entries'][0]['debit_amount'] === '22000.00', 'Collection ledger entry amount matches the total collected');

// passing a reference_id for a single-entry type is ignored - it still
// returns the full feed, since per-reference scoping would be meaningless.
$collectionLedgerWithBogusRef = $ledger->view('collection', 'does-not-matter', null, null);
assertTrue(count($collectionLedgerWithBogusRef['entries']) === 1, 'A reference_id is harmlessly ignored for single-entry ledger types');

// --- income and expense ledgers (cumulative revenue/expense totals) ---
$incomeLedger = $ledger->view('income', null, null, null);
assertTrue($incomeLedger['closing_balance'] === '5000.00', 'Income ledger closing_balance = cumulative income recorded');

$expenseLedger = $ledger->view('expense', null, null, null);
assertTrue($expenseLedger['closing_balance'] === '2000.00', 'Expense ledger closing_balance = cumulative expense recorded');

// --- cash ledger: referenced by the fixed 'cash' id, or by omitting reference_id entirely ---
$cashLedgerByRef = $ledger->view('cash', 'cash', null, null);
$cashLedgerFullFeed = $ledger->view('cash', null, null, null);
assertTrue($cashLedgerByRef['closing_balance'] === $cashLedgerFullFeed['closing_balance'], 'Cash ledger gives the same result whether queried by its fixed reference_id or as a full feed');
assertTrue($cashLedgerByRef['closing_balance'] === '3000.00', 'Cash ledger closing_balance nets the cash income (5000) against the cash expense (2000) - the collection was paid by bank, so it never touched cash');
assertTrue($cash->balance() === $cashLedgerByRef['closing_balance'], 'Ledger-reported cash balance matches CashService\'s own balance calculation exactly');

unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
$mysqlAdminPdo?->exec("DROP DATABASE IF EXISTS `{$mysqlDatabase}`");

echo "\nAll Phase 11 consolidated ledger smoke tests passed.\n";
