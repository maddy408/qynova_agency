#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Idempotent sample data seeder for all business modules.
 * Safe to run multiple times: if business data already exists, it skips
 * seeding without modifying or deleting any existing records.
 */

require __DIR__ . '/../vendor/autoload.php';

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
use App\Services\ExpenseCategoryService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\IncomeCategoryService;
use App\Services\IncomeService;
use App\Services\LandSaleService;
use App\Services\LandService;
use App\Services\SellerService;
use App\Support\AppKey;

$config = require __DIR__ . '/../config/config.php';
$connection = ConnectionFactory::fromConfig($config);
(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$pdo = $connection->pdo();

$userRepo = new UserRepository($connection);
$authService = new AuthService($userRepo, AppKey::get(getenv('APP_KEY_PATH') ?: null));
$ledgerRepo = new LedgerRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$bankService = new BankAccountService($connection, $bankRepo, $ledgerRepo);
$cashRepo = new CashTransactionRepository($connection);
$cashService = new CashService($cashRepo, $ledgerRepo);
$customerRepo = new CustomerRepository($connection);
$customerService = new CustomerService($customerRepo);
$financeRepo = new FinanceDocumentRepository($connection);
$financeService = new FinanceService($connection, $financeRepo, $customerRepo, $bankRepo, $ledgerRepo);
$collectionRepo = new CollectionRepository($connection);
$collectionService = new CollectionService($connection, $collectionRepo, $financeRepo, $bankRepo, $cashRepo, $ledgerRepo);
$landRepo = new LandRepository($connection);
$offerRepo = new LandRateOfferRepository($connection);
$landService = new LandService($landRepo, $offerRepo);
$sellerRepo = new SellerRepository($connection);
$sellerService = new SellerService($sellerRepo, $landRepo);
$buyerRepo = new BuyerRepository($connection);
$buyerService = new BuyerService($buyerRepo, $landRepo);
$landSaleRepo = new LandSaleRepository($connection);
$landSaleService = new LandSaleService($connection, $landSaleRepo, $landRepo, $sellerRepo, $buyerRepo, $bankRepo, $cashRepo, $ledgerRepo);
$incomeCatRepo = new IncomeCategoryRepository($connection);
$incomeCatService = new IncomeCategoryService($incomeCatRepo);
$incomeRepo = new IncomeEntryRepository($connection);
$incomeService = new IncomeService($connection, $incomeRepo, $incomeCatRepo, $bankRepo, $cashRepo, $ledgerRepo);
$expenseCatRepo = new ExpenseCategoryRepository($connection);
$expenseCatService = new ExpenseCategoryService($expenseCatRepo);
$expenseRepo = new ExpenseEntryRepository($connection);
$expenseService = new ExpenseService($connection, $expenseRepo, $expenseCatRepo, $bankRepo, $cashRepo, $ledgerRepo);

// 1. Ensure an admin user exists (reuse existing if already created)
$users = $userRepo->listAll();
if ($users === []) {
    $admin = $authService->createFirstAdmin('admin', 'Admin@1234', 'System Admin');
    echo "Created default admin user: admin / Admin@1234\n";
} else {
    $admin = $users[0];
    echo "Using existing user: {$admin['username']} ({$admin['full_name']})\n";
}
$adminId = $admin['id'];

// Add a sample staff user if not already present
if ($userRepo->findByUsername('staff1') === null) {
    $staffRole = $userRepo->findRoleByName('staff');
    if ($staffRole !== null) {
        $authService->createUser('staff1', 'Staff@1234', 'Karthik Staff', $staffRole['id']);
        echo "Created sample staff user: staff1 / Staff@1234\n";
    }
}

// Guard against duplicate seeding only when all core modules already have data
$existingCustomers = $customerRepo->search('');
$existingFinanceCount = (int) $pdo->query('SELECT COUNT(*) FROM finance_documents')->fetchColumn();
$existingLandCount = (int) $pdo->query('SELECT COUNT(*) FROM lands')->fetchColumn();
if ($existingCustomers !== [] && $existingFinanceCount > 0 && $existingLandCount > 0) {
    echo "Business data already exists (" . count($existingCustomers) . " customers). Skipping seed.\n";
    exit(0);
}

// 2. Bank Accounts & Cash
$existingBanks = $bankRepo->listAll();
if ($existingBanks === []) {
    $sbi = $bankService->create('SBI Main Account', 'State Bank of India', '30124567890', 'SBIN0001234', '2500000');
    $hdfc = $bankService->create('HDFC Operations', 'HDFC Bank', '50100987654321', 'HDFC0000456', '1000000');
    $bankService->deposit($sbi['id'], '150000', 'Capital infusion', $adminId);
    $bankService->withdraw($sbi['id'], '25000', 'Stationery & setup', $adminId);
} else {
    $sbi = $existingBanks[0];
    $hdfc = $existingBanks[1] ?? $existingBanks[0];
}

if ($cashRepo->currentBalance() === 0) {
    $cashService->receipt('300000', 'Opening cash in hand', $adminId);
    $cashService->payment('15000', 'Petty cash float', $adminId);
}

// 3. Customers
if ($existingCustomers === []) {
    $c1 = $customerService->create('Ramasamy K', '9876543210', '9876543211', 'T. Nagar, Chennai', 'Chennai', null, 'Regular finance client');
    $c2 = $customerService->create('Murugan S', '9876501234', null, 'RS Puram, Coimbatore', 'Coimbatore', null, 'Gold loan client');
    $c3 = $customerService->create('Lakshmi Devi', '9840123456', null, 'Anna Nagar, Madurai', 'Madurai', null, 'Monthly interest client');
    $c4 = $customerService->create('Karthik Raja', '9789012345', null, 'Thillai Nagar, Trichy', 'Trichy', null, 'Short-term document loan');
    $c5 = $customerService->create('Selvi P', '9944556677', null, 'Fairlands, Salem', 'Salem', null, 'New customer');
} else {
    [$c1, $c2, $c3, $c4] = array_pad($existingCustomers, 4, $existingCustomers[0]);
}

// 4. Finance Documents (document, gold, interest)
$existingFinance = $financeRepo->search('', null, null);
if ($existingFinance === []) {
    $fin1 = $financeService->create(
        $c1['id'], 'PT-1042', 'SY-210/A', '500000', '75000', 'manual',
        '2026-10-01', null, 'bank', $sbi['id'], null, null,
        'Document loan against plot', 'Original patta verified',
        'document', null, null, null, 180
    );
    $fin2 = $financeService->create(
        $c2['id'], null, null, '200000', '24000', 'manual',
        '2026-10-15', null, 'cash', null, null, null,
        'Gold loan disbursement', 'Sealed in locker #4',
        'gold', 'Gold Necklace & 2 Bangles', '32.50', '22K', 90
    );
    $fin3 = $financeService->create(
        $c3['id'], 'PT-3310', 'SY-88/C', '300000', '36000', 'monthly',
        '2026-11-01', null, 'bank', $hdfc['id'], 'CHQ-4410', '2026-11-01',
        'Interest loan disbursement', 'Monthly interest plan',
        'interest', null, null, null, 120
    );
    $fin4 = $financeService->create(
        $c4['id'], 'PT-2088', 'SY-45/B', '150000', '18000', 'manual',
        '2026-11-15', '2026-12-01', 'cash', null, null, null,
        'Short-term document loan', 'Due Dec 1',
        'document'
    );
} else {
    [$fin1, $fin2, $fin3] = array_pad($existingFinance, 3, $existingFinance[0]);
}

// 5. Collections
if ((int) $pdo->query('SELECT COUNT(*) FROM collections')->fetchColumn() === 0) {
    $collectionService->record($fin1['id'], '2026-11-05', '100000', '15000', 'bank', $sbi['id'], null, null, $adminId, 'First installment');
    $collectionService->record($fin2['id'], '2026-11-18', '50000', '8000', 'cash', null, null, null, $adminId, 'Part payment');
    $collectionService->record($fin3['id'], '2026-11-28', '75000', '9000', 'bank', $hdfc['id'], null, null, $adminId, 'Monthly collection');
}

// 6. Lands, Rate Offers, Sellers, Buyers & Land Sales
$land1 = $landService->create('Green Valley Plot A', 'OMR, Chennai', 'SY-101/1', 'PT-501', 'Subramanian V', '9443011223', '5', '120000', 'Corner residential plot');
$landService->addRateOffer($land1['id'], 'Anand Kumar', '9840011223', '5', '144000', null, 'Interested in immediate purchase');
$landService->addRateOffer($land1['id'], 'Prakash M', '9840099887', '5', '140000', null, 'Follow-up quote');
$seller1 = $sellerService->create($land1['id'], 'Subramanian V', '9443011223', 'OMR, Chennai', '600000', '120000');
$buyer1 = $buyerService->create($land1['id'], 'Anand Kumar', '9840011223', 'Adyar, Chennai', '720000', '100000');
$buyerService->create($land1['id'], 'Prakash M', '9840099887', 'Velachery, Chennai', '700000', '0');
$sale1 = $landSaleService->confirmSale($land1['id'], $seller1['id'], $buyer1['id'], '720000', '2026-11-15', 'Registered sale', $adminId);
$landSaleService->recordPayment($sale1['id'], 'part_payment', '200000', '2026-11-22', 'bank', $sbi['id'], 'RTGS part payment', $adminId);

$land2 = $landService->create('Lakeview Avenue Plot B', 'Porur, Chennai', 'SY-204/3', 'PT-502', 'Velmurugan T', '9444122334', '4', '150000', 'Lake-facing plot');
$landService->setStatus($land2['id'], 'reserved');
$landService->addRateOffer($land2['id'], 'Senthil Nathan', '9884022334', '4', '170000', null, 'Reserved with token');
$sellerService->create($land2['id'], 'Velmurugan T', '9444122334', 'Porur, Chennai', '600000', '150000');
$buyerService->create($land2['id'], 'Senthil Nathan', '9884022334', 'Anna Nagar, Chennai', '680000', '50000');

$land3 = $landService->create('Highway Corner Plot C', 'Tambaram, Chennai', 'SY-315/2', 'PT-503', 'Ganesan R', '9445566778', '6', '100000', 'Commercial highway frontage');
$landService->addRateOffer($land3['id'], 'Mohan Raj', '9790055667', '6', '115000', null, 'Initial enquiry');
$sellerService->create($land3['id'], 'Ganesan R', '9445566778', 'Tambaram, Chennai', '600000', '100000');

// 7. Income Categories & Entries
$incCat1 = $incomeCatService->create('Document Processing Fee');
$incCat2 = $incomeCatService->create('Commission & Brokerage');
$incCat3 = $incomeCatService->create('Property Rent');

$incomeService->create($incCat1['id'], '2026-11-02', '12500', 'cash', null, null, 'REC-101', 'Processing fees for November loans', $adminId);
$incomeService->create($incCat2['id'], '2026-11-16', '35000', 'bank', $sbi['id'], null, 'REC-102', 'Brokerage on Green Valley Plot A', $adminId);
$incomeService->create($incCat3['id'], '2026-11-25', '18000', 'bank', $hdfc['id'], null, 'REC-103', 'Monthly office sub-lease rent', $adminId);

// 8. Expense Categories & Entries
$expCat1 = $expenseCatService->create('Office Rent');
$expCat2 = $expenseCatService->create('Staff Salary');
$expCat3 = $expenseCatService->create('Legal & Registration');
$expCat4 = $expenseCatService->create('Utilities & Internet');

$expenseService->create($expCat1['id'], '2026-11-01', '25000', 'bank', $hdfc['id'], 'BILL-201', 'November office rent', $adminId);
$expenseService->create($expCat2['id'], '2026-11-05', '45000', 'bank', $sbi['id'], 'BILL-202', 'Staff salaries', $adminId);
$expenseService->create($expCat3['id'], '2026-11-12', '8500', 'cash', null, 'BILL-203', 'Document verification & stamp duty', $adminId);
$expenseService->create($expCat4['id'], '2026-11-20', '3200', 'cash', null, 'BILL-204', 'EB & Fiber internet bill', $adminId);

echo "Seed completed successfully for all modules!\n";
