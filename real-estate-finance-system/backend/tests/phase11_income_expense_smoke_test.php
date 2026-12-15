#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BankAccountRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\ExpenseEntryRepository;
use App\Repositories\IncomeCategoryRepository;
use App\Repositories\IncomeEntryRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BankAccountService;
use App\Services\BusinessException;
use App\Services\CashService;
use App\Services\ExpenseCategoryService;
use App\Services\ExpenseService;
use App\Services\IncomeCategoryService;
use App\Services\IncomeService;

// Runs against SQLite by default; set MYSQL_HOST to run against a
// throwaway MySQL database instead (same pattern as the other Phase 11
// suites, exercising LedgerRepository's MySQL seq_id path for the new
// 'income'/'expense' ledger types).
$mysqlHost = getenv('MYSQL_HOST');
$dbPath = sys_get_temp_dir() . '/rfms_phase11_income_expense_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$mysqlDatabase = 'rfms_phase11_income_expense_smoke_' . bin2hex(random_bytes(4));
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

$bankRepo = new BankAccountRepository($connection);
$cashRepo = new CashTransactionRepository($connection);
$ledgerRepo = new LedgerRepository($connection);
$banks = new BankAccountService($connection, $bankRepo, $ledgerRepo);
$cash = new CashService($cashRepo, $ledgerRepo);

$incomeCategoryRepo = new IncomeCategoryRepository($connection);
$incomeCategories = new IncomeCategoryService($incomeCategoryRepo);
$incomeEntryRepo = new IncomeEntryRepository($connection);
$income = new IncomeService($connection, $incomeEntryRepo, $incomeCategoryRepo, $bankRepo, $cashRepo, $ledgerRepo);

$expenseCategoryRepo = new ExpenseCategoryRepository($connection);
$expenseCategories = new ExpenseCategoryService($expenseCategoryRepo);
$expenseEntryRepo = new ExpenseEntryRepository($connection);
$expense = new ExpenseService($connection, $expenseEntryRepo, $expenseCategoryRepo, $bankRepo, $cashRepo, $ledgerRepo);

// --- categories ---
$rentCategory = $incomeCategories->create('Rent');
assertTrue($rentCategory['name'] === 'Rent', 'Income category created');

try {
    $incomeCategories->create('Rent');
    assertTrue(false, 'A duplicate income category name is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 409, 'A duplicate income category name is rejected');
}

$officeCategory = $expenseCategories->create('Office Supplies');
assertTrue($officeCategory['name'] === 'Office Supplies', 'Expense category created');

$allIncomeCategories = $incomeCategories->listAll();
assertTrue(count($allIncomeCategories) === 1, 'Income category list returns the created category');

// --- income via cash ---
$incomeEntry = $income->create($rentCategory['id'], '2026-05-01', '15000', 'cash', null, null, 'RCPT-001', 'May rent', $performedBy);
assertTrue($incomeEntry['amount'] === '15000.00', 'Income entry stores the exact amount');
assertTrue($cash->balance() === '15000.00', 'A cash income entry increases the cash balance');

try {
    $income->create('does-not-exist', '2026-05-01', '100', 'cash', null, null, null, null, $performedBy);
    assertTrue(false, 'Income against a missing category is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 404, 'Income against a missing category is rejected');
}

try {
    $income->create($rentCategory['id'], '2026-05-01', '0', 'cash', null, null, null, null, $performedBy);
    assertTrue(false, 'A zero-amount income entry is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'A zero-amount income entry is rejected');
}

// --- income via bank ---
$bank = $banks->create('Bank 1', 'Test Bank', null, null, '0');
$income->create($rentCategory['id'], '2026-05-10', '25000', 'bank', $bank['id'], 'BILL-1', null, 'Commercial rent', $performedBy);
$bankAfterIncome = current(array_filter($banks->listAll(), fn ($b) => $b['id'] === $bank['id']));
assertTrue($bankAfterIncome['current_balance'] === '25000.00', 'A bank income entry increases the bank balance');

try {
    $income->create($rentCategory['id'], '2026-05-10', '100', 'bank', null, null, null, null, $performedBy);
    assertTrue(false, 'A bank-method income entry without a valid bank account is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'A bank-method income entry without a valid bank account is rejected');
}

// --- expense via cash, with insufficient-funds protection ---
$expenseEntry = $expense->create($officeCategory['id'], '2026-05-15', '5000', 'cash', null, 'BILL-2', 'Stationery', $performedBy);
assertTrue($expenseEntry['amount'] === '5000.00', 'Expense entry stores the exact amount');
assertTrue($cash->balance() === '10000.00', 'A cash expense entry decreases the cash balance (15000 - 5000)');

try {
    $expense->create($officeCategory['id'], '2026-05-16', '999999', 'cash', null, null, null, $performedBy);
    assertTrue(false, 'An expense exceeding the cash balance is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An expense exceeding the cash balance is rejected');
}

// --- expense via bank, with insufficient-funds protection ---
$expense->create($officeCategory['id'], '2026-05-20', '10000', 'bank', $bank['id'], null, null, $performedBy);
$bankAfterExpense = current(array_filter($banks->listAll(), fn ($b) => $b['id'] === $bank['id']));
assertTrue($bankAfterExpense['current_balance'] === '15000.00', 'A bank expense entry decreases the bank balance (25000 - 10000)');

try {
    $expense->create($officeCategory['id'], '2026-05-21', '999999', 'bank', $bank['id'], null, null, $performedBy);
    assertTrue(false, 'An expense exceeding the bank balance is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An expense exceeding the bank balance is rejected');
}

// --- search / date filtering ---
$mayEntries = $income->search('2026-05-01', '2026-05-31', null);
assertTrue(count($mayEntries) === 2, 'Income search finds both May entries');
$filteredByCategory = $income->search(null, null, $rentCategory['id']);
assertTrue(count($filteredByCategory) === 2, 'Income search filters by category');

// --- income/expense ledgers accumulate as running totals ---
$incomeLedger = $ledgerRepo->listByTypeAndReference('income', 'income');
assertTrue(count($incomeLedger) === 2, 'Two income ledger entries posted (cash + bank income)');
assertTrue((int) end($incomeLedger)['running_balance'] === 4000000, 'Income ledger running balance = total income to date (15000 + 25000 = 40000.00)');

$expenseLedger = $ledgerRepo->listByTypeAndReference('expense', 'expense');
assertTrue(count($expenseLedger) === 2, 'Two expense ledger entries posted (cash + bank expense)');
assertTrue((int) end($expenseLedger)['running_balance'] === 1500000, 'Expense ledger running balance = total expense to date (5000 + 10000 = 15000.00)');

unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
$mysqlAdminPdo?->exec("DROP DATABASE IF EXISTS `{$mysqlDatabase}`");

echo "\nAll Phase 11 income & expense smoke tests passed.\n";
