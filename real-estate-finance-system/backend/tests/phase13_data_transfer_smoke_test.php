#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\BankAccountRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\ExpenseEntryRepository;
use App\Repositories\IncomeCategoryRepository;
use App\Repositories\IncomeEntryRepository;
use App\Repositories\LandRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\BankAccountService;
use App\Services\CustomerService;
use App\Services\ExcelExportService;
use App\Services\ExcelImportService;
use App\Services\ExpenseCategoryService;
use App\Services\ExpenseService;
use App\Services\IncomeCategoryService;
use App\Services\IncomeService;
use App\Services\LandService;
use App\Support\DataTransferModules;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Runs against SQLite by default; set MYSQL_HOST to run against a
// throwaway MySQL database instead (same pattern as every other Phase
// 11-13 suite).
$mysqlHost = getenv('MYSQL_HOST');
$dbPath = sys_get_temp_dir() . '/rfms_phase13_data_transfer_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$mysqlDatabase = 'rfms_phase13_data_transfer_smoke_' . bin2hex(random_bytes(4));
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
$customerService = new CustomerService($customerRepo);

$landRepo = new LandRepository($connection);
$landService = new LandService($landRepo, new \App\Repositories\LandRateOfferRepository($connection));

$ledgerRepo = new LedgerRepository($connection);
$bankRepo = new BankAccountRepository($connection);
$bankService = new BankAccountService($connection, $bankRepo, $ledgerRepo);

$incomeCategoryRepo = new IncomeCategoryRepository($connection);
$incomeCategoryService = new IncomeCategoryService($incomeCategoryRepo);
$incomeEntryRepo = new IncomeEntryRepository($connection);
$incomeService = new IncomeService($connection, $incomeEntryRepo, $incomeCategoryRepo, $bankRepo, new \App\Repositories\CashTransactionRepository($connection), $ledgerRepo);

$expenseCategoryRepo = new ExpenseCategoryRepository($connection);
$expenseCategoryService = new ExpenseCategoryService($expenseCategoryRepo);
$expenseEntryRepo = new ExpenseEntryRepository($connection);
$cashRepo = new \App\Repositories\CashTransactionRepository($connection);
$expenseService = new ExpenseService($connection, $expenseEntryRepo, $expenseCategoryRepo, $bankRepo, $cashRepo, $ledgerRepo);

$export = new ExcelExportService($connection);
$import = new ExcelImportService($connection, $customerService, $landService, $incomeService, $expenseService);

// --- seed some data so exports have real content ---
$customerService->create('Ramasamy', '9000000001', null, 'Chennai', 'TN', null);
$bank = $bankService->create('Bank 1', 'Test Bank', null, null, '0');
$rentCategory = $incomeCategoryService->create('Rent');
$officeCategory = $expenseCategoryService->create('Office Supplies');
$incomeService->create($rentCategory['id'], '2026-05-10', '25000', 'cash', null, null, null, null, $performedBy);

// --- EXPORT: every one of the 15 modules produces a real, non-empty .xlsx ---
foreach (DataTransferModules::MODULES as $key => $label) {
    $result = $export->exportModule($key, null, null);
    assertTrue(is_file($result['path']) && filesize($result['path']) > 0, "Export module \"{$key}\" ({$label}) produces a real non-empty .xlsx file");
    @unlink($result['path']);
}

$completeResult = $export->exportModule('complete', null, null);
$completeSpreadsheet = IOFactory::load($completeResult['path']);
assertTrue($completeSpreadsheet->getSheetCount() === 14, 'Complete Business Data export has one sheet per module (14)');
@unlink($completeResult['path']);

// --- date-range filtering actually filters ---
$janOnly = $export->exportModule('income', '2026-01-01', '2026-01-31');
$janSheet = IOFactory::load($janOnly['path'])->getActiveSheet();
assertTrue($janSheet->getHighestRow() === 1, 'A date range excluding the only income entry returns zero data rows (just the header)');
@unlink($janOnly['path']);

// --- IMPORT: template download for every importable module ---
foreach (DataTransferModules::IMPORTABLE_MODULES as $key => $label) {
    $result = $import->generateTemplate($key);
    $sheet = IOFactory::load($result['path'])->getActiveSheet();
    assertTrue($sheet->getHighestRow() >= 2, "Import template for \"{$key}\" ({$label}) has a header row and an example row");
    @unlink($result['path']);
}

function buildUploadXlsx(array $headerRow, array $dataRows): string
{
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    foreach ($headerRow as $col => $header) {
        $sheet->setCellValue([$col + 1, 1], $header);
    }
    foreach ($dataRows as $rowIndex => $row) {
        foreach ($row as $col => $value) {
            $sheet->setCellValue([$col + 1, $rowIndex + 2], $value);
        }
    }
    $path = sys_get_temp_dir() . '/rfms_phase13_upload_' . bin2hex(random_bytes(4)) . '.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

// --- Customers import: one valid row, one missing-required-field row, one duplicate-mobile row ---
$customersUpload = buildUploadXlsx(
    ['Name', 'Mobile', 'Alternate Mobile', 'Address', 'City', 'Notes'],
    [
        ['New Customer', '9111111111', '', 'Madurai', 'Madurai', ''],
        ['', '9222222222', '', '', '', ''], // missing required name
        ['Duplicate Mobile', '9000000001', '', '', '', ''], // mobile already used by Ramasamy
    ],
);
$customersValidation = $import->validate('customers', $customersUpload);
@unlink($customersUpload);
assertTrue($customersValidation['summary']['total'] === 3, 'Customers import validation sees all 3 rows');
assertTrue($customersValidation['summary']['valid'] === 1, 'Customers import validation finds exactly 1 valid row');
assertTrue($customersValidation['summary']['invalid'] === 1, 'Customers import validation finds exactly 1 invalid row (missing name)');
assertTrue($customersValidation['summary']['duplicate'] === 1, 'Customers import validation finds exactly 1 duplicate row (mobile already exists)');

$customersBeforeImport = (int) $connection->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
$customersImportResult = $import->import('customers', $customersValidation['rows'], $performedBy);
assertTrue($customersImportResult['created'] === 1, 'Customers import creates exactly the 1 valid row');
assertTrue($customersImportResult['skipped_duplicate'] === 1, 'Customers import skips the duplicate row');
assertTrue($customersImportResult['failed'] === 1, 'Customers import reports the invalid row as failed');
$customersAfterImport = (int) $connection->pdo()->query('SELECT COUNT(*) FROM customers')->fetchColumn();
assertTrue($customersAfterImport === $customersBeforeImport + 1, 'Exactly one new customer row actually exists in the database after import');

// --- error report contains only the invalid/duplicate rows ---
$errorReport = $import->errorReport('customers', $customersValidation['rows']);
$errorSheet = IOFactory::load($errorReport['path'])->getActiveSheet();
assertTrue($errorSheet->getHighestRow() === 3, 'Error report has a header row plus exactly 2 problem rows (invalid + duplicate)');
@unlink($errorReport['path']);

// --- Land import: valid row, invalid amount, duplicate survey number ---
$landRepoBeforeCount = (int) $connection->pdo()->query('SELECT COUNT(*) FROM lands')->fetchColumn();
$landsUpload = buildUploadXlsx(
    ['Land Name', 'Location', 'Survey Number', 'Patta Number', 'Owner Name', 'Owner Mobile', 'Cent', 'Rate Per Cent', 'Notes'],
    [
        ['North Field', 'Madurai', 'SY-900', '', '', '', '3.00', '60000.00', ''],
        ['Bad Rate Field', 'Madurai', 'SY-901', '', '', '', '3.00', 'not-a-number', ''],
    ],
);
$landValidation = $import->validate('land', $landsUpload);
@unlink($landsUpload);
assertTrue($landValidation['summary']['valid'] === 1, 'Land import validation finds exactly 1 valid row');
assertTrue($landValidation['summary']['invalid'] === 1, 'Land import validation rejects the row with an unparseable rate');

$landImportResult = $import->import('land', $landValidation['rows'], $performedBy);
assertTrue($landImportResult['created'] === 1, 'Land import creates exactly the 1 valid row');
$landAfterImport = (int) $connection->pdo()->query('SELECT COUNT(*) FROM lands')->fetchColumn();
assertTrue($landAfterImport === $landRepoBeforeCount + 1, 'Exactly one new land row actually exists in the database after import');

// Importing the SAME file again is now entirely duplicates (by survey number).
$landValidationAgain = $import->validate('land', buildUploadXlsx(
    ['Land Name', 'Location', 'Survey Number', 'Patta Number', 'Owner Name', 'Owner Mobile', 'Cent', 'Rate Per Cent', 'Notes'],
    [['North Field', 'Madurai', 'SY-900', '', '', '', '3.00', '60000.00', '']],
));
assertTrue($landValidationAgain['summary']['duplicate'] === 1, 'Re-importing the same survey number is correctly flagged as a duplicate, not re-created');

// --- Income import: valid cash row, unknown category, unknown bank account, bad date ---
$incomeUpload = buildUploadXlsx(
    ['Category', 'Date (YYYY-MM-DD)', 'Amount', 'Payment Method (cash/bank/upi/cheque)', 'Bank Account Name (if not cash)', 'Bill Number', 'Receipt Number', 'Narration'],
    [
        ['Rent', '2026-06-01', '15000.00', 'cash', '', '', '', 'June rent'],
        ['Nonexistent Category', '2026-06-02', '1000.00', 'cash', '', '', '', ''],
        ['Rent', '2026-06-03', '2000.00', 'bank', 'Nonexistent Bank', '', '', ''],
        ['Rent', '2026-06-99', '2000.00', 'cash', '', '', '', ''], // invalid date
    ],
);
$incomeValidation = $import->validate('income', $incomeUpload);
@unlink($incomeUpload);
assertTrue($incomeValidation['summary']['valid'] === 1, 'Income import validation finds exactly 1 valid row');
assertTrue($incomeValidation['summary']['invalid'] === 3, 'Income import validation rejects unknown category, unknown bank account, and an invalid date (3 rows)');

$cashBalanceBeforeIncomeImport = $incomeService->search(null, null, null); // just to prove service is reachable; real check below
$incomeImportResult = $import->import('income', $incomeValidation['rows'], $performedBy);
assertTrue($incomeImportResult['created'] === 1, 'Income import creates exactly the 1 valid row');
assertTrue($incomeImportResult['failed'] === 3, 'Income import reports the 3 invalid rows as failed, not silently skipped');

$incomeLedgerAfter = $ledgerRepo->listByTypeAndReference('income', 'income');
$totalIncomeDebit = array_sum(array_map(static fn ($r) => (int) $r['debit_amount'], $incomeLedgerAfter));
assertTrue($totalIncomeDebit === 4000000, 'Imported income row actually posted to the real ledger via IncomeService (25000 + 15000 = 40000.00), proving import never bypasses business logic');

// --- Expense import: valid row that exceeds cash balance must fail, not silently succeed ---
$expenseUpload = buildUploadXlsx(
    ['Category', 'Date (YYYY-MM-DD)', 'Amount', 'Payment Method (cash/bank/upi/cheque)', 'Bank Account Name (if not cash)', 'Bill Number', 'Narration'],
    [
        ['Office Supplies', '2026-06-05', '5000.00', 'cash', '', '', 'Stationery'],
        ['Office Supplies', '2026-06-06', '999999.00', 'cash', '', '', 'Way too much'],
    ],
);
$expenseValidation = $import->validate('expenses', $expenseUpload);
@unlink($expenseUpload);
assertTrue($expenseValidation['summary']['valid'] === 2, 'Both expense rows pass dry-run validation (insufficient-funds is only checked for real at import time)');

$expenseImportResult = $import->import('expenses', $expenseValidation['rows'], $performedBy);
assertTrue($expenseImportResult['created'] === 1, 'Expense import creates the one row cash can actually cover');
assertTrue($expenseImportResult['failed'] === 1, 'Expense import reports the insufficient-funds row as failed rather than overdrawing cash');
assertTrue(str_contains($expenseImportResult['rows'][1]['errors'][0], 'Insufficient'), 'The failed expense row carries the real BusinessException message from ExpenseService, not a generic one');

// --- import rejects a module it doesn't support ---
try {
    $import->generateTemplate('collections');
    assertTrue(false, 'Requesting an import template for an unsupported module is rejected');
} catch (\App\Services\BusinessException $e) {
    assertTrue($e->statusCode === 422, 'Requesting an import template for an unsupported module is rejected');
}

// --- cleanup ---
unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
$mysqlAdminPdo?->exec("DROP DATABASE IF EXISTS `{$mysqlDatabase}`");

echo "\nAll Phase 13 data transfer (Excel import/export) smoke tests passed.\n";
