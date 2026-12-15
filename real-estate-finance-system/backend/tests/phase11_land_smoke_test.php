#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BankAccountRepository;
use App\Repositories\BuyerRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\LandRateOfferRepository;
use App\Repositories\LandRepository;
use App\Repositories\LandSaleRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SellerRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BankAccountService;
use App\Services\BusinessException;
use App\Services\BuyerService;
use App\Services\CashService;
use App\Services\LandSaleService;
use App\Services\LandService;
use App\Services\SellerService;

// Runs against SQLite by default; set MYSQL_HOST to run against a
// throwaway MySQL database instead (same pattern as phase11_business_
// modules_smoke_test.php, exercising LedgerRepository's MySQL seq_id path).
$mysqlHost = getenv('MYSQL_HOST');
$dbPath = sys_get_temp_dir() . '/rfms_phase11_land_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$mysqlDatabase = 'rfms_phase11_land_smoke_' . bin2hex(random_bytes(4));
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

$landRepo = new LandRepository($connection);
$offerRepo = new LandRateOfferRepository($connection);
$sellerRepo = new SellerRepository($connection);
$buyerRepo = new BuyerRepository($connection);
$saleRepo = new LandSaleRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$cashRepo = new CashTransactionRepository($connection);
$ledgerRepo = new LedgerRepository($connection);

$lands = new LandService($landRepo, $offerRepo);
$sellers = new SellerService($sellerRepo, $landRepo);
$buyers = new BuyerService($buyerRepo, $landRepo);
$banks = new BankAccountService($connection, $bankRepo, $ledgerRepo);
$cash = new CashService($cashRepo, $ledgerRepo);
$sales = new LandSaleService($connection, $saleRepo, $landRepo, $sellerRepo, $buyerRepo, $bankRepo, $cashRepo, $ledgerRepo);

$auth = new AuthService(new UserRepository($connection), 'test-secret');
$admin = $auth->createFirstAdmin('owner', 'Secret123!', 'Owner Admin');
$performedBy = $admin['id'];

// --- land creation ---
$land = $lands->create('North Field', 'Village Road', 'SURVEY-1', 'PATTA-1', 'Original Owner', '9000000001', '2.50', '50000', null);
assertTrue($land['total_cent'] === '2.50', 'Land stores total_cent as an exact decimal string');
assertTrue($land['rate_per_cent'] === '50000.00', 'Land stores rate_per_cent exactly');
assertTrue($land['total_land_value'] === '125000.00', 'total_land_value = cent x rate_per_cent (2.50 x 50000 = 125000)');
assertTrue($land['status'] === 'available', 'New land defaults to available status');

try {
    $lands->create('', null, null, null, null, null, '1', '100', null);
    assertTrue(false, 'An empty land name is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An empty land name is rejected');
}

$updated = $lands->update($land['id'], 'North Field (renamed)', 'Village Road', 'SURVEY-1', 'PATTA-1', 'Original Owner', '9000000001', '3.00', '60000', 'Updated notes');
assertTrue($updated['total_land_value'] === '180000.00', 'Updating cent/rate recomputes total_land_value (3.00 x 60000 = 180000)');

$reserved = $lands->setStatus($land['id'], 'reserved');
assertTrue($reserved['status'] === 'reserved', 'Land status can be set to reserved directly');
$lands->setStatus($land['id'], 'available');

try {
    $lands->setStatus($land['id'], 'sold');
    assertTrue(false, 'Setting status directly to "sold" is rejected - only confirmSale can do that');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Setting status directly to "sold" is rejected - only confirmSale can do that');
}

$found = $lands->search('North Field', null);
assertTrue(count($found) === 1, 'Land search finds by partial name');

// --- person-wise rate comparison ---
$lands->addRateOffer($land['id'], 'Person A', '9111111111', '3.00', '55000', null, null);
$lands->addRateOffer($land['id'], 'Person B', '9222222222', '3.00', '65000', null, 'Best offer so far');
$summary = $lands->addRateOffer($land['id'], 'Person C', '9333333333', '3.00', '60000', '5000', null);

assertTrue(count($summary['offers']) === 3, 'All three rate offers are recorded');
assertTrue($summary['highest_rate'] === '65000.00', 'Highest rate is correctly identified');
assertTrue($summary['lowest_rate'] === '55000.00', 'Lowest rate is correctly identified');
assertTrue($summary['average_rate'] === '60000.00', 'Average rate is correctly computed ((55000+65000+60000)/3 = 60000)');

// --- seller & buyer ---
$seller = $sellers->create($land['id'], 'Original Owner', '9000000001', 'Village Road', '180000', '60000');
assertTrue($seller['purchase_rate'] === '60000.00', 'Seller purchase_rate stored exactly');

$buyerLow = $buyers->create($land['id'], 'Low Bidder', '9444444444', null, '170000', '0');
$buyerHigh = $buyers->create($land['id'], 'High Bidder', '9555555555', null, '200000', '50000');
assertTrue($buyerHigh['balance'] === '150000.00', 'Buyer balance = offer_amount - advance (200000 - 50000)');

try {
    $buyers->create($land['id'], 'Bad Bidder', null, null, '100000', '150000');
    assertTrue(false, 'An advance exceeding the offer amount is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An advance exceeding the offer amount is rejected');
}

$buyerList = $buyers->listByLand($land['id']);
assertTrue($buyerList[0]['buyer_name'] === 'High Bidder', 'Buyer list is ordered by highest offer first');

// --- bank account for sale payments ---
$bank = $banks->create('Bank 1', 'Test Bank', null, null, '0');

// --- confirm the sale to the high bidder ---
$sale = $sales->confirmSale($land['id'], $seller['id'], $buyerHigh['id'], '200000', '2026-03-01', 'Sale agreement #1', $performedBy);
assertTrue($sale['sale_amount'] === '200000.00', 'Land sale stores the agreed sale_amount');
assertTrue($sale['profit_amount'] === '20000.00', 'Profit = sale_amount - (land cent x seller purchase_rate) = 200000 - (3.00 x 60000=180000) = 20000');
assertTrue($sale['amount_collected'] === '0.00', 'No payments collected yet at confirmation');

$landAfterSale = $lands->findByIdOrFail($land['id']);
assertTrue($landAfterSale['status'] === 'sold', 'Confirming a sale moves the land to status=sold');

try {
    $sales->confirmSale($land['id'], $seller['id'], $buyerLow['id'], '170000', '2026-03-02', null, $performedBy);
    assertTrue(false, 'A second sale on an already-sold land is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 409, 'A second sale on an already-sold land is rejected');
}

try {
    $otherLand = $lands->create('Other Field', null, null, null, null, null, '1', '1000', null);
    $sales->confirmSale($otherLand['id'], null, $buyerHigh['id'], '1000', '2026-03-01', null, $performedBy);
    assertTrue(false, 'Confirming a sale with a buyer that belongs to a different land is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Confirming a sale with a buyer that belongs to a different land is rejected');
}

// --- land sale payments ---
$afterAdvance = $sales->recordPayment($sale['id'], 'advance', '50000', '2026-03-05', 'cash', null, 'Advance payment', $performedBy);
assertTrue($afterAdvance['amount_collected'] === '50000.00', 'Cash advance payment updates amount_collected');
assertTrue($cash->balance() === '50000.00', 'Cash advance payment increases cash balance');

$afterBalance = $sales->recordPayment($sale['id'], 'balance', '150000', '2026-04-01', 'bank', $bank['id'], 'Final balance', $performedBy);
assertTrue($afterBalance['amount_collected'] === '200000.00', 'Bank balance payment brings amount_collected to the full sale_amount');

$bankList = $banks->listAll();
$thisBank = current(array_filter($bankList, fn ($b) => $b['id'] === $bank['id']));
assertTrue($thisBank['current_balance'] === '150000.00', 'Bank balance increases by the land sale payment received via bank');

try {
    $sales->recordPayment($sale['id'], 'installment', '1', '2026-04-02', 'cash', null, null, $performedBy);
    assertTrue(false, 'A payment exceeding the remaining outstanding balance is rejected');
} catch (BusinessException $e) {
    assertTrue($e->statusCode === 422, 'A payment exceeding the remaining outstanding balance is rejected');
}

$payments = $sales->listPayments($sale['id']);
assertTrue(count($payments) === 2, 'Both payments appear in the land sale payment history');

// --- land_sale ledger reflects both payments with a running balance ---
$landSaleLedger = $ledgerRepo->listByTypeAndReference('land_sale', $sale['id']);
assertTrue(count($landSaleLedger) === 2, 'Two ledger entries posted for the two land sale payments');
assertTrue((int) end($landSaleLedger)['running_balance'] === 20000000, 'land_sale ledger running balance reaches the full sale amount (200000.00 in minor units)');

// --- sold land is preserved, not deleted, and excluded from "available" filter ---
$available = $lands->search(null, 'available');
assertTrue(!in_array($land['id'], array_column($available, 'id'), true), 'A sold land no longer appears in the available-status filter');
$all = $lands->search(null, null);
assertTrue(in_array($land['id'], array_column($all, 'id'), true), 'A sold land is still present in the unfiltered list (never deleted)');

unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
$mysqlAdminPdo?->exec("DROP DATABASE IF EXISTS `{$mysqlDatabase}`");

echo "\nAll Phase 11 land management smoke tests passed.\n";
