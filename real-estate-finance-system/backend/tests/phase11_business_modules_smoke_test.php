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
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BankAccountService;
use App\Services\BusinessException;
use App\Services\CashService;
use App\Services\CollectionService;
use App\Services\CustomerService;
use App\Services\FinanceService;

// Runs against SQLite by default; set MYSQL_HOST (+ MYSQL_PORT/USERNAME/
// PASSWORD) to run the identical assertions against a throwaway MySQL
// database instead - this is what actually exercises LedgerRepository's
// MySQL seq_id ordering path (SQLite's implicit rowid needs no such
// column, so only a real MySQL run proves that branch).
$mysqlHost = getenv('MYSQL_HOST');
$dbPath = sys_get_temp_dir() . '/rfms_phase11_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$mysqlDatabase = 'rfms_phase11_smoke_' . bin2hex(random_bytes(4));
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
$adminId = $admin['id'];

$customerRepo = new CustomerRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$cashRepo = new CashTransactionRepository($connection);
$financeRepo = new FinanceDocumentRepository($connection);
$collectionRepo = new CollectionRepository($connection);
$ledgerRepo = new LedgerRepository($connection);

$customers = new CustomerService($customerRepo);
$banks = new BankAccountService($connection, $bankRepo, $ledgerRepo);
$cash = new CashService($cashRepo, $ledgerRepo);
$finance = new FinanceService($connection, $financeRepo, $customerRepo, $bankRepo, $ledgerRepo);
$collections = new CollectionService($connection, $collectionRepo, $financeRepo, $bankRepo, $cashRepo, $ledgerRepo);

// --- customers ---
$customer = $customers->create('Ramasamy', '9876543210', null, 'Main Street', 'Chennai', null);
assertTrue($customer['customer_code'] === 'CUST-00001', 'First customer gets code CUST-00001');
assertTrue($customer['status'] === 'active', 'New customer defaults to active status');

try {
    $customers->create('', null, null, null, null, null);
    assertTrue(false, 'An empty customer name is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An empty customer name is rejected');
}

$updated = $customers->update($customer['id'], 'Ramasamy K', '9876543210', null, 'Main Street', 'Chennai', 'VIP');
assertTrue($updated['name'] === 'Ramasamy K', 'Customer update persists');

$deactivated = $customers->setStatus($customer['id'], 'inactive');
assertTrue($deactivated['status'] === 'inactive', 'Customer status can be set to inactive');
$customers->setStatus($customer['id'], 'active');

$found = $customers->search('Ramasamy');
assertTrue(count($found) === 1, 'Customer search finds by partial name');

// --- bank accounts ---
$bank = $banks->create('Bank 1', 'State Bank', '1234567890', 'SBIN0000001', '100000');
assertTrue($bank['current_balance'] === '100000.00', 'Bank account opens with the given opening balance (as a decimal string)');

$afterDeposit = $banks->deposit($bank['id'], '5000', 'Test deposit', $adminId);
assertTrue($afterDeposit['current_balance'] === '105000.00', 'Deposit increases current_balance');

$afterWithdraw = $banks->withdraw($bank['id'], '2000', 'Test withdrawal', $adminId);
assertTrue($afterWithdraw['current_balance'] === '103000.00', 'Withdrawal decreases current_balance');

try {
    $banks->withdraw($bank['id'], '999999', null, $adminId);
    assertTrue(false, 'Withdrawing more than the balance is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Withdrawing more than the balance is rejected');
}

$bankTransactions = $banks->listTransactions($bank['id']);
assertTrue(count($bankTransactions) === 2, 'Bank transaction history shows the deposit and withdrawal');

// --- cash ---
assertTrue($cash->balance() === '0.00', 'Cash balance starts at zero');
$cash->receipt('5000', 'Opening cash', $adminId);
assertTrue($cash->balance() === '5000.00', 'Cash receipt increases balance');
$cash->payment('1000', 'Office supplies', $adminId);
assertTrue($cash->balance() === '4000.00', 'Cash payment decreases balance');

try {
    $cash->payment('999999', null, $adminId);
    assertTrue(false, 'A cash payment exceeding the balance is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'A cash payment exceeding the balance is rejected');
}

// --- finance ---
$financeDoc = $finance->create(
    $customer['id'], 'PATTA-1', 'SURVEY-1', '500000', '60000', 'monthly',
    '2026-01-01', '2027-01-01', 'bank', $bank['id'], null, null, 'First finance', null,
);
assertTrue($financeDoc['document_number'] === 'FIN-00001', 'First finance document gets number FIN-00001');
assertTrue($financeDoc['principal_amount'] === '500000.00', 'Principal amount stored exactly');
assertTrue($financeDoc['principal_collected'] === '0.00', 'No principal collected yet');

try {
    $finance->create('does-not-exist', null, null, '100', '0', 'manual', '2026-01-01', null, 'cash', null, null, null, null, null);
    assertTrue(false, 'Finance creation against a missing customer is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 404, 'Finance creation against a missing customer is rejected');
}

// --- collections: bank payment ---
$result = $collections->record($financeDoc['id'], '2026-02-01', '50000', '6000', 'bank', $bank['id'], null, null, $adminId, 'First installment');
assertTrue($result['finance_document']['principal_collected'] === '50000.00', 'Collection updates principal_collected');
assertTrue($result['finance_document']['profit_collected'] === '6000.00', 'Collection updates profit_collected');

$bankAfterCollection = $banks->listAll();
$thisBank = current(array_filter($bankAfterCollection, fn ($b) => $b['id'] === $bank['id']));
assertTrue($thisBank['current_balance'] === '159000.00', 'Bank balance increases by the full collected amount (103000 + 56000)');

// --- collections: cash payment, second finance doc ---
$financeDoc2 = $finance->create($customer['id'], null, null, '100000', '10000', 'fixed', '2026-01-01', null, 'cash', null, null, null, null, null);
$cashBefore = $cash->balance();
$collections->record($financeDoc2['id'], '2026-02-05', '20000', '2000', 'cash', null, null, null, $adminId, 'Cash installment');
assertTrue($cash->balance() === '26000.00', 'Cash collection increases cash balance (4000 + 22000)');

// --- over-collection is rejected ---
try {
    $collections->record($financeDoc2['id'], '2026-03-01', '999999', '0', 'cash', null, null, null, $adminId, null);
    assertTrue(false, 'Collecting more than the outstanding principal is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Collecting more than the outstanding principal is rejected');
}

$history = $collections->listByFinanceDocument($financeDoc['id']);
assertTrue(count($history) === 1, 'Collection history lists the recorded collection');
assertTrue($history[0]['principal_collected'] === '50000.00', 'Collection history reports the correct amount');

// --- ledger running balances are correct and ordered ---
$customerLedger = $ledgerRepo->listByTypeAndReference('customer', $customer['id']);
assertTrue(count($customerLedger) === 4, 'Customer ledger has 4 entries: 2 finance issuances + 2 collections');
$lastBalance = end($customerLedger)['running_balance'];
// owed: 560000 + 110000 = 670000; paid: 56000 + 22000 = 78000 -> still owed 592000
assertTrue((int) $lastBalance === 59200000, 'Customer ledger running balance correctly nets financed vs collected amounts (minor units)');

$principalLedger = $ledgerRepo->listByTypeAndReference('principal', $financeDoc['id']);
assertTrue(count($principalLedger) === 2, 'Principal ledger for the first finance doc has the issuance + one collection');
assertTrue((int) end($principalLedger)['running_balance'] === 45000000, 'Principal ledger running balance = 500000 - 50000 (in minor units)');

unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
$mysqlAdminPdo?->exec("DROP DATABASE IF EXISTS `{$mysqlDatabase}`");

echo "\nAll Phase 11 business module smoke tests passed.\n";
