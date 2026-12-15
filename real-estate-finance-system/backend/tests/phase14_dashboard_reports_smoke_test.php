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
use App\Repositories\CollectionRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\ExpenseEntryRepository;
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\IncomeCategoryRepository;
use App\Repositories\IncomeEntryRepository;
use App\Repositories\LandRateOfferRepository;
use App\Repositories\LandRepository;
use App\Repositories\LandSaleRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SellerRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BankAccountService;
use App\Services\BuyerService;
use App\Services\CashService;
use App\Services\CollectionService;
use App\Services\CustomerService;
use App\Services\DashboardService;
use App\Services\ExpenseCategoryService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\IncomeCategoryService;
use App\Services\IncomeService;
use App\Services\LandSaleService;
use App\Services\LandService;
use App\Services\LedgerService;
use App\Services\ReportService;
use App\Services\SellerService;

// Runs against SQLite by default; set MYSQL_HOST to run against a
// throwaway MySQL database instead (same pattern as every other suite
// in this backend).
$mysqlHost = getenv('MYSQL_HOST');
$dbPath = sys_get_temp_dir() . '/rfms_phase14_dashboard_reports_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$mysqlDatabase = 'rfms_phase14_dashboard_reports_smoke_' . bin2hex(random_bytes(4));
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
$customers = new CustomerService($customerRepo);

$ledgerRepo = new LedgerRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$banks = new BankAccountService($connection, $bankRepo, $ledgerRepo);

$financeRepo = new FinanceDocumentRepository($connection);
$finance = new FinanceService($connection, $financeRepo, $customerRepo, $bankRepo, $ledgerRepo);

$collectionRepo = new CollectionRepository($connection);
$cashRepo = new CashTransactionRepository($connection);
$collections = new CollectionService($connection, $collectionRepo, $financeRepo, $bankRepo, $cashRepo, $ledgerRepo);

$incomeCategoryRepo = new IncomeCategoryRepository($connection);
$incomeCategories = new IncomeCategoryService($incomeCategoryRepo);
$incomeEntryRepo = new IncomeEntryRepository($connection);
$income = new IncomeService($connection, $incomeEntryRepo, $incomeCategoryRepo, $bankRepo, $cashRepo, $ledgerRepo);

$expenseCategoryRepo = new ExpenseCategoryRepository($connection);
$expenseCategories = new ExpenseCategoryService($expenseCategoryRepo);
$expenseEntryRepo = new ExpenseEntryRepository($connection);
$expense = new ExpenseService($connection, $expenseEntryRepo, $expenseCategoryRepo, $bankRepo, $cashRepo, $ledgerRepo);

$landRepo = new LandRepository($connection);
$rateOfferRepo = new LandRateOfferRepository($connection);
$lands = new LandService($landRepo, $rateOfferRepo);

$sellerRepo = new SellerRepository($connection);
$sellers = new SellerService($sellerRepo, $landRepo);

$buyerRepo = new BuyerRepository($connection);
$buyers = new BuyerService($buyerRepo, $landRepo);

$landSaleRepo = new LandSaleRepository($connection);
$landSales = new LandSaleService($connection, $landSaleRepo, $landRepo, $sellerRepo, $buyerRepo, $bankRepo, $cashRepo, $ledgerRepo);

$dashboard = new DashboardService($connection);
$ledgerServiceForReports = new LedgerService($ledgerRepo, $connection);
$reports = new ReportService($connection, $ledgerServiceForReports);

$today = gmdate('Y-m-d');

// --- seed realistic cross-module data ---
$customer = $customers->create('Ramasamy', '9000000001', null, 'Chennai', 'TN', null);
$bank = $banks->create('Bank 1', 'Test Bank', null, null, '100000');
$doc = $finance->create($customer['id'], null, null, '500000', '60000', 'manual', $today, null, 'bank', $bank['id'], null, null, null, null);
$collections->record($doc['id'], $today, '50000', '6000', 'bank', $bank['id'], null, null, $performedBy, null);

$rentCategory = $incomeCategories->create('Rent');
$income->create($rentCategory['id'], $today, '25000', 'cash', null, null, null, null, $performedBy);

$officeCategory = $expenseCategories->create('Office Supplies');
$expense->create($officeCategory['id'], $today, '5000', 'cash', null, null, null, $performedBy);

$northField = $lands->create('North Field', 'Madurai', 'SY-100', null, null, null, '3.00', '60000', null);
$lands->addRateOffer($northField['id'], 'P1', null, '3.00', '65000', null, null);
$sellers->create($northField['id'], 'S1', null, null, '180000', '60000');
$northBuyer = $buyers->create($northField['id'], 'B1', null, null, '220000', '50000');

$southField = $lands->create('South Field', 'Madurai', 'SY-200', null, null, null, '2.00', '50000', null);
$southSeller = $sellers->create($southField['id'], 'S2', null, null, '100000', '45000');
$southBuyer = $buyers->create($southField['id'], 'B2', null, null, '120000', '0');
$sale = $landSales->confirmSale($southField['id'], $southSeller['id'], $southBuyer['id'], '120000', $today, null, $performedBy);

// --- DASHBOARD ---
$summary = $dashboard->summary();
assertTrue($summary['total_principal'] === '500000.00', 'Dashboard: total principal');
assertTrue($summary['principal_collected'] === '50000.00', 'Dashboard: principal collected');
assertTrue($summary['principal_outstanding'] === '450000.00', 'Dashboard: principal outstanding');
assertTrue($summary['total_profit_billed'] === '60000.00', 'Dashboard: total profit (billed)');
assertTrue($summary['profit_collected'] === '6000.00', 'Dashboard: profit collected');
assertTrue($summary['profit_outstanding'] === '54000.00', 'Dashboard: profit outstanding');
assertTrue($summary['total_outstanding'] === '504000.00', 'Dashboard: total outstanding (450000 + 54000)');
assertTrue($summary['todays_collection'] === '56000.00', "Dashboard: today's collection (50000 + 6000)");
assertTrue($summary['monthly_collection'] === '56000.00', 'Dashboard: monthly collection');

// Phase 4 redesign: distribution/collection-framed primary cards.
assertTrue($summary['total_distributed'] === '500000.00', 'Dashboard: total distributed (= total principal)');
assertTrue($summary['total_collection'] === '56000.00', 'Dashboard: total collection (50000 principal + 6000 profit collected)');
assertTrue($summary['total_received'] === '81000.00', 'Dashboard: total received (56000 collection + 25000 income)');
assertTrue($summary['total_profit'] === '6000.00', 'Dashboard: total profit now means profit ACTUALLY collected, not billed');
assertTrue($summary['pending_collection'] === '0.00', 'Dashboard: pending collection is 0 - the one document has no due_date, so nothing counts as overdue yet');
assertTrue($summary['todays_distribution'] === '500000.00', "Dashboard: today's distribution (the document's start_date is today)");
assertTrue($summary['todays_profit'] === '6000.00', "Dashboard: today's profit (the collection happened today)");
assertTrue($summary['cash_in_hand'] === '20000.00', 'Dashboard: cash in hand (25000 income - 5000 expense)');
assertTrue(count($summary['banks']) === 1 && $summary['banks'][0]['name'] === 'Bank 1' && $summary['banks'][0]['balance'] === '156000.00', 'Dashboard: bank balance (100000 opening + 56000 collection)');
assertTrue($summary['total_income'] === '25000.00', 'Dashboard: total income');
assertTrue($summary['total_expense'] === '5000.00', 'Dashboard: total expense');
assertTrue($summary['available_lands'] === 1, 'Dashboard: available lands count (North Field)');
assertTrue($summary['sold_lands'] === 1, 'Dashboard: sold lands count (South Field)');

assertTrue(count($summary['charts']['daily_collection']) === 14, 'Dashboard chart: daily collection has 14 days');
assertTrue(end($summary['charts']['daily_collection'])['value'] === '56000.00', "Dashboard chart: today's daily collection bucket");
assertTrue(count($summary['charts']['monthly_collection']) === 12, 'Dashboard chart: monthly collection has 12 months');
assertTrue(end($summary['charts']['monthly_collection'])['value'] === '56000.00', 'Dashboard chart: current month collection bucket');
assertTrue(count($summary['charts']['income_vs_expense']) === 6, 'Dashboard chart: income vs expense has 6 months');
$currentMonthIE = end($summary['charts']['income_vs_expense']);
assertTrue($currentMonthIE['income'] === '25000.00' && $currentMonthIE['expense'] === '5000.00', 'Dashboard chart: income vs expense current month values');
assertTrue($summary['charts']['profit_summary'][0]['value'] === '6000.00' && $summary['charts']['profit_summary'][1]['value'] === '54000.00', 'Dashboard chart: profit summary (collected vs outstanding)');
assertTrue($summary['charts']['outstanding_summary'][0]['value'] === '450000.00' && $summary['charts']['outstanding_summary'][1]['value'] === '54000.00', 'Dashboard chart: outstanding summary (principal vs profit)');

// --- FINANCE REPORTS ---
$principalReport = $reports->run('finance', 'principal', null, null);
assertTrue(count($principalReport['rows']) === 1 && $principalReport['rows'][0][2] === '500000.00' && $principalReport['rows'][0][4] === '450000.00', 'Finance report (principal): correct amount and outstanding');

$customerFinance = $reports->run('finance', 'customer_finance', null, null);
assertTrue($customerFinance['rows'][0][0] === 'Ramasamy' && $customerFinance['rows'][0][1] === 1 && $customerFinance['rows'][0][5] === '504000.00', 'Finance report (customer_finance): grouped totals correct');

$totalOutstanding = $reports->run('finance', 'total_outstanding', null, null);
assertTrue(count($totalOutstanding['rows']) === 1 && $totalOutstanding['rows'][0][4] === '504000.00', 'Finance report (total_outstanding): single row with correct total');

// --- COLLECTION REPORTS ---
$dailyCollection = $reports->run('collections', 'daily', null, null);
assertTrue($dailyCollection['rows'][0][0] === $today && $dailyCollection['rows'][0][4] === '56000.00', 'Collection report (daily): correct date and total');

$customerWiseCollection = $reports->run('collections', 'customer_wise', null, null);
assertTrue($customerWiseCollection['rows'][0][0] === 'Ramasamy' && $customerWiseCollection['rows'][0][4] === '56000.00', 'Collection report (customer_wise): grouped by customer');

$staffWiseCollection = $reports->run('collections', 'staff_wise', null, null);
assertTrue($staffWiseCollection['rows'][0][0] === 'Owner Admin' && $staffWiseCollection['rows'][0][1] === 1, 'Collection report (staff_wise): grouped by collecting staff');

// --- ACCOUNT REPORTS ---
$profitLoss = $reports->run('accounts', 'profit_loss', null, null);
assertTrue($profitLoss['summary']['revenue'] === '31000.00', 'Account report (profit_loss): revenue = income + profit collected (25000 + 6000)');
assertTrue($profitLoss['summary']['expense'] === '5000.00', 'Account report (profit_loss): expense');
assertTrue($profitLoss['summary']['net'] === '26000.00', 'Account report (profit_loss): net (31000 - 5000)');

$incomeReport = $reports->run('accounts', 'income', null, null);
assertTrue(count($incomeReport['rows']) === 1 && $incomeReport['rows'][0][1] === 'Rent' && $incomeReport['rows'][0][2] === '25000.00', 'Account report (income): correct category and amount');

// --- LAND REPORTS ---
$availableLand = $reports->run('land', 'available', null, null);
assertTrue(count($availableLand['rows']) === 1 && $availableLand['rows'][0][0] === 'North Field', 'Land report (available): only North Field');

$soldLand = $reports->run('land', 'sold', null, null);
assertTrue(count($soldLand['rows']) === 1 && $soldLand['rows'][0][0] === 'South Field', 'Land report (sold): only South Field');

$buyerReport = $reports->run('land', 'buyer', null, null);
assertTrue(count($buyerReport['rows']) === 2, 'Land report (buyer): both buyers across both lands');

$sellerReport = $reports->run('land', 'seller', null, null);
assertTrue(count($sellerReport['rows']) === 2, 'Land report (seller): both sellers across both lands');

$rateComparison = $reports->run('land', 'rate_comparison', null, null);
assertTrue(count($rateComparison['rows']) === 1 && $rateComparison['rows'][0][1] === 'P1' && $rateComparison['rows'][0][3] === '65000.00', 'Land report (rate_comparison): the one rate offer on North Field');

$purchaseVsSale = $reports->run('land', 'purchase_vs_sale', null, null);
assertTrue($purchaseVsSale['rows'][0][0] === 'South Field' && $purchaseVsSale['rows'][0][3] === '90000.00' && $purchaseVsSale['rows'][0][4] === '120000.00' && $purchaseVsSale['rows'][0][5] === '30000.00', 'Land report (purchase_vs_sale): purchase cost (2 x 45000), sale amount, and profit (120000 - 90000)');

$landProfit = $reports->run('land', 'land_profit', null, null);
assertTrue($landProfit['rows'][0][3] === '30000.00' && $landProfit['summary']['total_profit'] === '30000.00', 'Land report (land_profit): correct profit and summary total');

// --- date-range filtering actually filters (yesterday-only window excludes all of today's data) ---
$yesterday = gmdate('Y-m-d', strtotime('-1 day'));
$filteredOut = $reports->run('finance', 'principal', '2000-01-01', $yesterday);
assertTrue(count($filteredOut['rows']) === 0, 'Date-range filtering excludes rows outside the given window');

// --- unknown category/type rejected ---
try {
    $reports->run('finance', 'not_a_real_type', null, null);
    assertTrue(false, 'An unknown report type is rejected');
} catch (\App\Services\BusinessException $e) {
    assertTrue($e->statusCode === 422, 'An unknown report type is rejected');
}

// --- export produces a real, non-empty .xlsx ---
$exportResult = $reports->export('land', 'land_profit', null, null);
assertTrue(is_file($exportResult['path']) && filesize($exportResult['path']) > 0, 'Report export produces a real non-empty .xlsx file');
@unlink($exportResult['path']);

// --- pending_collection: a dedicated, genuinely overdue document ---
// (the main fixture's own document has no due_date, so it never counts
// as pending - this proves the non-zero path actually works. Placed at
// the very end, after every other assertion in this file, so adding a
// new finance document here cannot shift any earlier report/dashboard
// total that was already checked against a known fixture.)
$overdueDoc = $finance->create($customer['id'], null, null, '10000', '0', 'manual', '2020-01-01', '2020-02-01', 'cash', null, null, null, null, null);
$summaryWithOverdue = $dashboard->summary();
assertTrue($summaryWithOverdue['pending_collection'] === '10000.00', 'Dashboard: pending collection reflects a genuinely overdue, fully-unpaid document');
$collections->record($overdueDoc['id'], $today, '4000', '0', 'cash', null, null, null, $performedBy, 'Partial payment against the overdue document');
$summaryAfterPartial = $dashboard->summary();
assertTrue($summaryAfterPartial['pending_collection'] === '6000.00', 'Dashboard: pending collection decreases correctly after a partial payment against the overdue amount');

// --- cleanup ---
unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
$mysqlAdminPdo?->exec("DROP DATABASE IF EXISTS `{$mysqlDatabase}`");

echo "\nAll Phase 14 dashboard & reports smoke tests passed.\n";
