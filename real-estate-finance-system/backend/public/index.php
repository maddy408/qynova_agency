<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Controllers\AuthController;
use App\Controllers\BackupController;
use App\Controllers\BankController;
use App\Controllers\BuyerController;
use App\Controllers\CashController;
use App\Controllers\CollectionController;
use App\Controllers\CustomerController;
use App\Controllers\DashboardController;
use App\Controllers\DataTransferController;
use App\Controllers\ExpenseController;
use App\Controllers\FinanceController;
use App\Controllers\IncomeController;
use App\Controllers\LandController;
use App\Controllers\LedgerController;
use App\Controllers\LandSaleController;
use App\Controllers\LicenseController;
use App\Controllers\NetworkSettingsController;
use App\Controllers\ReportController;
use App\Controllers\SellerController;
use App\Database\ConnectionFactory;
use App\Repositories\BackupHistoryRepository;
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
use App\Repositories\LicenseStateRepository;
use App\Repositories\SellerRepository;
use App\Repositories\SystemSettingRepository;
use App\Repositories\UserRepository;
use App\Services\AuthException;
use App\Services\AuthService;
use App\Services\BackupService;
use App\Services\BankAccountService;
use App\Services\BuyerService;
use App\Services\BusinessException;
use App\Services\CashService;
use App\Services\CollectionService;
use App\Services\CustomerService;
use App\Services\DashboardService;
use App\Services\ExcelExportService;
use App\Services\ExcelImportService;
use App\Services\ExpenseCategoryService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\IncomeCategoryService;
use App\Services\IncomeService;
use App\Services\LandSaleService;
use App\Services\LandService;
use App\Services\LedgerService;
use App\Services\LicenseClientException;
use App\Services\LicenseClientService;
use App\Services\LicenseFileImportService;
use App\Services\LicenseGuardService;
use App\Services\NetworkSettingsService;
use App\Services\ReportService;
use App\Services\SellerService;
use App\Support\AppKey;
use App\Http\Router;

$config = require __DIR__ . '/../config/config.php';

// --- CORS (local dev only - the packaged app serves the SPA from the same
// origin as this API via the Pendrive installer's local server, Part 10,
// so this never runs in production). Reflects the requesting dev-server
// origin unless CORS_ALLOWED_ORIGIN pins one explicitly - several Vite dev
// ports get used across sibling projects on this machine.
$allowedOrigin = getenv('CORS_ALLOWED_ORIGIN') ?: ($_SERVER['HTTP_ORIGIN'] ?? 'http://localhost:5173');
header("Access-Control-Allow-Origin: {$allowedOrigin}");
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$connection = ConnectionFactory::fromConfig($config);
$userRepository = new UserRepository($connection);
$signingSecret = AppKey::get(getenv('APP_KEY_PATH') ?: null);
$authService = new AuthService($userRepository, $signingSecret);
$authController = new AuthController($authService);

$licenseStateRepository = new LicenseStateRepository($connection);
$deviceIdPath = getenv('DEVICE_ID_PATH') ?: null;
$licenseClientService = new LicenseClientService($licenseStateRepository, $config['license_server_url'], $deviceIdPath);
$licenseGuardService = new LicenseGuardService($licenseStateRepository, $config['license_public_key'], $config['license_product_code'], $deviceIdPath, $config['qynova_public_key']);
$licenseFileImportService = new LicenseFileImportService($licenseStateRepository, $config['qynova_public_key'], $deviceIdPath);
$licenseController = new LicenseController($licenseClientService, $licenseGuardService, $authService, $licenseFileImportService);

$customerRepository = new CustomerRepository($connection);
$customerService = new CustomerService($customerRepository);
$customerController = new CustomerController($customerService, $authService);

$ledgerRepository = new LedgerRepository($connection);

$bankAccountRepository = new BankAccountRepository($connection);
$bankAccountService = new BankAccountService($connection, $bankAccountRepository, $ledgerRepository);
$bankController = new BankController($bankAccountService, $authService);

$cashTransactionRepository = new CashTransactionRepository($connection);
$cashService = new CashService($cashTransactionRepository, $ledgerRepository);
$cashController = new CashController($cashService, $authService);

$financeDocumentRepository = new FinanceDocumentRepository($connection);
$financeService = new FinanceService($connection, $financeDocumentRepository, $customerRepository, $bankAccountRepository, $ledgerRepository);
$financeController = new FinanceController($financeService, $authService);

$collectionRepository = new CollectionRepository($connection);
$collectionService = new CollectionService($connection, $collectionRepository, $financeDocumentRepository, $bankAccountRepository, $cashTransactionRepository, $ledgerRepository);
$collectionController = new CollectionController($collectionService, $authService);

$landRepository = new LandRepository($connection);
$landRateOfferRepository = new LandRateOfferRepository($connection);
$landService = new LandService($landRepository, $landRateOfferRepository);
$landController = new LandController($landService, $authService);

$sellerRepository = new SellerRepository($connection);
$sellerService = new SellerService($sellerRepository, $landRepository);
$sellerController = new SellerController($sellerService, $authService);

$buyerRepository = new BuyerRepository($connection);
$buyerService = new BuyerService($buyerRepository, $landRepository);
$buyerController = new BuyerController($buyerService, $authService);

$landSaleRepository = new LandSaleRepository($connection);
$landSaleService = new LandSaleService($connection, $landSaleRepository, $landRepository, $sellerRepository, $buyerRepository, $bankAccountRepository, $cashTransactionRepository, $ledgerRepository);
$landSaleController = new LandSaleController($landSaleService, $authService);

$incomeCategoryRepository = new IncomeCategoryRepository($connection);
$incomeCategoryService = new IncomeCategoryService($incomeCategoryRepository);
$incomeEntryRepository = new IncomeEntryRepository($connection);
$incomeService = new IncomeService($connection, $incomeEntryRepository, $incomeCategoryRepository, $bankAccountRepository, $cashTransactionRepository, $ledgerRepository);
$incomeController = new IncomeController($incomeService, $incomeCategoryService, $authService);

$expenseCategoryRepository = new ExpenseCategoryRepository($connection);
$expenseCategoryService = new ExpenseCategoryService($expenseCategoryRepository);
$expenseEntryRepository = new ExpenseEntryRepository($connection);
$expenseService = new ExpenseService($connection, $expenseEntryRepository, $expenseCategoryRepository, $bankAccountRepository, $cashTransactionRepository, $ledgerRepository);
$expenseController = new ExpenseController($expenseService, $expenseCategoryService, $authService);

$ledgerService = new LedgerService($ledgerRepository, $connection);
$ledgerController = new LedgerController($ledgerService, $authService);

$backupHistoryRepository = new BackupHistoryRepository($connection);
$systemSettingRepository = new SystemSettingRepository($connection);
$backupService = new BackupService($connection, $backupHistoryRepository, $systemSettingRepository, $config['backups_path'], $config['attachments_path']);
$backupController = new BackupController($backupService, $authService);

$networkSettingsService = new NetworkSettingsService($systemSettingRepository);
$networkSettingsController = new NetworkSettingsController($networkSettingsService, $authService);

$excelExportService = new ExcelExportService($connection);
$excelImportService = new ExcelImportService($connection, $customerService, $landService, $incomeService, $expenseService);
$dataTransferController = new DataTransferController($excelExportService, $excelImportService, $authService);

$dashboardService = new DashboardService($connection);
$dashboardController = new DashboardController($dashboardService, $authService);

$reportService = new ReportService($connection, $ledgerService);
$reportController = new ReportController($reportService, $authService);

$rawBody = file_get_contents('php://input');
$input = [];
if ($rawBody !== false && $rawBody !== '') {
    $decoded = json_decode($rawBody, true);
    $input = is_array($decoded) ? $decoded : [];
}

$authorizationHeader = null;
foreach (['HTTP_AUTHORIZATION', 'Authorization'] as $key) {
    if (isset($_SERVER[$key])) {
        $authorizationHeader = $_SERVER[$key];
        break;
    }
}
if ($authorizationHeader === null && function_exists('apache_request_headers')) {
    $headers = apache_request_headers() ?: [];
    $authorizationHeader = $headers['Authorization'] ?? null;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

$router = new Router();

$router->get('/api/auth/status', fn () => $authController->status());
$router->post('/api/auth/setup', fn () => $authController->setup($input));
$router->post('/api/auth/login', fn () => $authController->login($input));
$router->get('/api/auth/me', fn () => $authController->me($authorizationHeader));
$router->post('/api/auth/logout', fn () => $authController->logout($authorizationHeader));
$router->post('/api/auth/change-password', fn () => $authController->changeOwnPassword($input, $authorizationHeader));
$router->get('/api/auth/users', fn () => $authController->listUsers($authorizationHeader));
$router->post('/api/auth/users', fn () => $authController->createUser($input, $authorizationHeader));
$router->post('/api/auth/users/{id}/activate', fn (array $p) => $authController->setUserActive($p, true, $authorizationHeader));
$router->post('/api/auth/users/{id}/deactivate', fn (array $p) => $authController->setUserActive($p, false, $authorizationHeader));
$router->post('/api/auth/users/{id}/reset-password', fn (array $p) => $authController->adminResetPassword($input, $p, $authorizationHeader));

// Pre-login gate (Part 1's chit-fund-style flow: license activation is
// checked BEFORE first-run owner setup or login, so these two must be
// reachable with no token at all) - registered ahead of the authenticated
// ones below only for readability; route matching doesn't depend on order.
$router->get('/api/license/public-status', fn () => $licenseController->publicStatus());
$router->post('/api/license/public-import', fn () => $licenseController->publicImportFile($input));
$router->post('/api/license/public-activate', fn () => $licenseController->publicActivate($input));

$router->get('/api/license/status', fn () => $licenseController->status($authorizationHeader));
$router->post('/api/license/activate', fn () => $licenseController->activate($input, $authorizationHeader));
$router->post('/api/license/import', fn () => $licenseController->importFile($input, $authorizationHeader));

$router->get('/api/settings/network', fn () => $networkSettingsController->show($authorizationHeader));
$router->post('/api/settings/network', fn () => $networkSettingsController->update($input, $authorizationHeader));

$router->get('/api/customers', fn () => $customerController->search($_GET, $authorizationHeader));
$router->post('/api/customers', fn () => $customerController->create($input, $authorizationHeader));
$router->get('/api/customers/{id}', fn (array $p) => $customerController->show($p, $authorizationHeader));
$router->post('/api/customers/{id}', fn (array $p) => $customerController->update($input, $p, $authorizationHeader));
$router->post('/api/customers/{id}/status', fn (array $p) => $customerController->setStatus($input, $p, $authorizationHeader));
$router->post('/api/customers/{id}/delete', fn (array $p) => $customerController->delete($p, $authorizationHeader));

$router->get('/api/banks', fn () => $bankController->list($authorizationHeader));
$router->post('/api/banks', fn () => $bankController->create($input, $authorizationHeader));
$router->post('/api/banks/{id}', fn (array $p) => $bankController->update($input, $p, $authorizationHeader));
$router->post('/api/banks/{id}/delete', fn (array $p) => $bankController->delete($p, $authorizationHeader));
$router->post('/api/banks/{id}/deposit', fn (array $p) => $bankController->deposit($input, $p, $authorizationHeader));
$router->post('/api/banks/{id}/withdraw', fn (array $p) => $bankController->withdraw($input, $p, $authorizationHeader));
$router->get('/api/banks/{id}/transactions', fn (array $p) => $bankController->listTransactions($p, $authorizationHeader));

$router->get('/api/cash', fn () => $cashController->status($authorizationHeader));
$router->post('/api/cash/receipt', fn () => $cashController->receipt($input, $authorizationHeader));
$router->post('/api/cash/payment', fn () => $cashController->payment($input, $authorizationHeader));
$router->post('/api/cash/{id}/delete', fn (array $p) => $cashController->delete($p, $authorizationHeader));

$router->get('/api/finance', fn () => $financeController->search($_GET, $authorizationHeader));
$router->post('/api/finance', fn () => $financeController->create($input, $authorizationHeader));
$router->get('/api/finance/{id}', fn (array $p) => $financeController->show($p, $authorizationHeader));
$router->post('/api/finance/{id}', fn (array $p) => $financeController->update($input, $p, $authorizationHeader));
$router->post('/api/finance/{id}/close', fn (array $p) => $financeController->close($input, $p, $authorizationHeader));
$router->post('/api/finance/{id}/delete', fn (array $p) => $financeController->delete($p, $authorizationHeader));
$router->get('/api/finance/{id}/collections', fn (array $p) => $collectionController->listForFinance($p, $authorizationHeader));

$router->post('/api/collections', fn () => $collectionController->record($input, $authorizationHeader));
$router->get('/api/collections', fn () => $collectionController->listRecent($_GET, $authorizationHeader));

$router->get('/api/lands', fn () => $landController->search($_GET, $authorizationHeader));
$router->post('/api/lands', fn () => $landController->create($input, $authorizationHeader));
$router->get('/api/lands/{id}', fn (array $p) => $landController->show($p, $authorizationHeader));
$router->post('/api/lands/{id}', fn (array $p) => $landController->update($input, $p, $authorizationHeader));
$router->post('/api/lands/{id}/status', fn (array $p) => $landController->setStatus($input, $p, $authorizationHeader));
$router->post('/api/lands/{id}/delete', fn (array $p) => $landController->delete($p, $authorizationHeader));
$router->get('/api/lands/{id}/rate-offers', fn (array $p) => $landController->listRateOffers($p, $authorizationHeader));
$router->post('/api/lands/{id}/rate-offers', fn (array $p) => $landController->addRateOffer($input, $p, $authorizationHeader));

$router->get('/api/lands/{id}/sellers', fn (array $p) => $sellerController->listForLand($p, $authorizationHeader));
$router->post('/api/lands/{id}/sellers', fn (array $p) => $sellerController->create($input, $p, $authorizationHeader));

$router->get('/api/buyers', fn () => $buyerController->listAll($authorizationHeader));
$router->post('/api/buyers', fn () => $buyerController->createIndependent($input, $authorizationHeader));
$router->get('/api/lands/{id}/buyers', fn (array $p) => $buyerController->listForLand($p, $authorizationHeader));
$router->post('/api/lands/{id}/buyers', fn (array $p) => $buyerController->create($input, $p, $authorizationHeader));

$router->get('/api/land-sales', fn () => $landSaleController->listAll($authorizationHeader));
$router->get('/api/lands/{id}/sales', fn (array $p) => $landSaleController->listForLand($p, $authorizationHeader));
$router->post('/api/lands/{id}/sale', fn (array $p) => $landSaleController->confirm($input, $p, $authorizationHeader));
$router->get('/api/land-sales/{id}', fn (array $p) => $landSaleController->show($p, $authorizationHeader));
$router->post('/api/land-sales/{id}/payments', fn (array $p) => $landSaleController->recordPayment($input, $p, $authorizationHeader));
$router->get('/api/land-sales/{id}/payments', fn (array $p) => $landSaleController->listPayments($p, $authorizationHeader));

$router->get('/api/income/categories', fn () => $incomeController->listCategories($authorizationHeader));
$router->post('/api/income/categories', fn () => $incomeController->createCategory($input, $authorizationHeader));
$router->get('/api/income', fn () => $incomeController->search($_GET, $authorizationHeader));
$router->post('/api/income', fn () => $incomeController->create($input, $authorizationHeader));
$router->post('/api/income/{id}/delete', fn (array $p) => $incomeController->delete($p, $authorizationHeader));

$router->get('/api/expense/categories', fn () => $expenseController->listCategories($authorizationHeader));
$router->post('/api/expense/categories', fn () => $expenseController->createCategory($input, $authorizationHeader));
$router->get('/api/expense', fn () => $expenseController->search($_GET, $authorizationHeader));
$router->post('/api/expense', fn () => $expenseController->create($input, $authorizationHeader));
$router->post('/api/expense/{id}/delete', fn (array $p) => $expenseController->delete($p, $authorizationHeader));

$router->get('/api/ledger/transactions', fn () => $ledgerController->transactionLedger($_GET, $authorizationHeader));
$router->get('/api/ledger/{type}', fn (array $p) => $ledgerController->view($_GET, $p, $authorizationHeader));

$router->get('/api/backup/history', fn () => $backupController->history($authorizationHeader));
$router->post('/api/backup/full', fn () => $backupController->createFull($authorizationHeader));
$router->post('/api/backup/export', fn () => $backupController->createExport($input, $authorizationHeader));
$router->post('/api/backup/restore/validate', fn () => $backupController->restoreValidate($input, $authorizationHeader));
$router->post('/api/backup/restore/execute', fn () => $backupController->restoreExecute($input, $authorizationHeader));
$router->post('/api/backup/restore/upload', fn () => $backupController->uploadForRestore($authorizationHeader));
$router->get('/api/backup/automatic/status', fn () => $backupController->automaticStatus($authorizationHeader));
$router->post('/api/backup/automatic/run-due', fn () => $backupController->automaticRunDue($authorizationHeader));

$router->get('/api/data-transfer/modules', fn () => $dataTransferController->modules($authorizationHeader));
$router->post('/api/data-transfer/import/{module}/validate', fn (array $p) => $dataTransferController->importValidate($p['module'], $authorizationHeader));
$router->post('/api/data-transfer/import/{module}/confirm', fn (array $p) => $dataTransferController->importConfirm($input, $p['module'], $authorizationHeader));

$router->get('/api/dashboard/summary', fn () => $dashboardController->summary($authorizationHeader));

$router->get('/api/reports/{category}/{type}', fn (array $p) => $reportController->run($p['category'], $p['type'], $_GET, $authorizationHeader));

// Streams a zip/xlsx directly and exits - bypasses the JSON pipeline below
// entirely on success, so these are handled before the router ever sees them.
if ($method === 'GET' && preg_match('#^/api/backup/([A-Za-z0-9\-]+)/download$#', $path, $downloadMatch)) {
    try {
        $backupController->download($downloadMatch[1], $authorizationHeader);
    } catch (AuthException|BusinessException $e) {
        http_response_code($e->statusCode);
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

if ($method === 'GET' && preg_match('#^/api/data-transfer/export/([a-z_]+)$#', $path, $exportMatch)) {
    try {
        $dataTransferController->exportModule($exportMatch[1], $_GET, $authorizationHeader);
    } catch (AuthException|BusinessException $e) {
        http_response_code($e->statusCode);
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

if ($method === 'GET' && preg_match('#^/api/data-transfer/import/([a-z_]+)/template$#', $path, $templateMatch)) {
    try {
        $dataTransferController->importTemplate($templateMatch[1], $authorizationHeader);
    } catch (AuthException|BusinessException $e) {
        http_response_code($e->statusCode);
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

if ($method === 'POST' && preg_match('#^/api/data-transfer/import/([a-z_]+)/error-report$#', $path, $errorReportMatch)) {
    try {
        $dataTransferController->importErrorReport($input, $errorReportMatch[1], $authorizationHeader);
    } catch (AuthException|BusinessException $e) {
        http_response_code($e->statusCode);
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

if ($method === 'GET' && preg_match('#^/api/reports/([a-z_]+)/([a-z_]+)/export$#', $path, $reportExportMatch)) {
    try {
        $reportController->export($reportExportMatch[1], $reportExportMatch[2], $_GET, $authorizationHeader);
    } catch (AuthException|BusinessException $e) {
        http_response_code($e->statusCode);
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

try {
    $result = $router->dispatch($method, $path);
} catch (AuthException $e) {
    $result = ['status' => $e->statusCode, 'body' => ['error' => $e->getMessage()]];
} catch (LicenseClientException $e) {
    $result = ['status' => $e->statusCode, 'body' => ['error' => $e->getMessage()]];
} catch (BusinessException $e) {
    $result = ['status' => $e->statusCode, 'body' => ['error' => $e->getMessage()]];
} catch (\Throwable $e) {
    error_log('[realestate-finance backend] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    $result = ['status' => 500, 'body' => ['error' => 'Internal server error.']];
}

http_response_code($result['status']);
header('Content-Type: application/json');
echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
