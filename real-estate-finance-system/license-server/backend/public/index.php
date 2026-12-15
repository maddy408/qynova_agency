<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use LicenseServer\Controllers\ActivationController;
use LicenseServer\Controllers\AdminAuthController;
use LicenseServer\Controllers\CustomerController;
use LicenseServer\Controllers\LicenseController;
use LicenseServer\Controllers\ProductController;
use LicenseServer\Database\MySQLConnection;
use LicenseServer\Http\Router;
use LicenseServer\Repositories\CustomerRepository;
use LicenseServer\Repositories\LicenseAdminRepository;
use LicenseServer\Repositories\LicenseRepository;
use LicenseServer\Repositories\ProductRepository;
use LicenseServer\Services\ActivationService;
use LicenseServer\Services\AdminAuthService;
use LicenseServer\Services\CustomerService;
use LicenseServer\Services\LicenseService;
use LicenseServer\Services\LicenseServerException;
use LicenseServer\Support\AppKey;

$config = require __DIR__ . '/../config/config.php';

$allowedOrigin = getenv('CORS_ALLOWED_ORIGIN') ?: ($_SERVER['HTTP_ORIGIN'] ?? 'http://localhost:5173');
header("Access-Control-Allow-Origin: {$allowedOrigin}");
header('Vary: Origin');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$connection = new MySQLConnection(
    $config['mysql']['host'],
    $config['mysql']['port'],
    $config['mysql']['database'],
    $config['mysql']['username'],
    $config['mysql']['password'],
    $config['mysql']['charset'],
);

$adminRepo = new LicenseAdminRepository($connection);
$customerRepo = new CustomerRepository($connection);
$productRepo = new ProductRepository($connection);
$licenseRepo = new LicenseRepository($connection);

$signingSecret = AppKey::get(getenv('APP_KEY_PATH') ?: null);
$authService = new AdminAuthService($adminRepo, $signingSecret);
$customerService = new CustomerService($customerRepo);
$licenseService = new LicenseService($licenseRepo, $customerRepo, $productRepo);
$activationService = new ActivationService($connection, $licenseRepo, $productRepo, getenv('SIGNING_KEY_PATH') ?: null);

$authController = new AdminAuthController($authService);
$customerController = new CustomerController($customerService, $authService);
$productController = new ProductController($productRepo, $authService);
$licenseController = new LicenseController($licenseService, $authService);
$activationController = new ActivationController($activationService);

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

$router->get('/api/admin/auth/status', fn () => $authController->status());
$router->post('/api/admin/auth/setup', fn () => $authController->setup($input));
$router->post('/api/admin/auth/login', fn () => $authController->login($input));
$router->get('/api/admin/auth/me', fn () => $authController->me($authorizationHeader));
$router->post('/api/admin/auth/logout', fn () => $authController->logout($authorizationHeader));

$router->get('/api/admin/customers', fn () => $customerController->search($_GET, $authorizationHeader));
$router->post('/api/admin/customers', fn () => $customerController->create($input, $authorizationHeader));
$router->get('/api/admin/customers/{id}', fn (array $p) => $customerController->show($p, $authorizationHeader));
$router->post('/api/admin/customers/{id}', fn (array $p) => $customerController->update($input, $p, $authorizationHeader));

$router->get('/api/admin/products', fn () => $productController->list($authorizationHeader));

$router->get('/api/admin/licenses', fn () => $licenseController->search($_GET, $authorizationHeader));
$router->post('/api/admin/licenses', fn () => $licenseController->generate($input, $authorizationHeader));
$router->get('/api/admin/licenses/{id}', fn (array $p) => $licenseController->show($p, $authorizationHeader));
$router->post('/api/admin/licenses/{id}/status', fn (array $p) => $licenseController->setStatus($input, $p, $authorizationHeader));
$router->post('/api/admin/licenses/{id}/details', fn (array $p) => $licenseController->updateDetails($input, $p, $authorizationHeader));
$router->get('/api/admin/licenses/{id}/devices', fn (array $p) => $licenseController->listDevices($p, $authorizationHeader));
$router->post('/api/admin/licenses/{id}/devices/{deviceRowId}/deactivate', fn (array $p) => $licenseController->deactivateDevice($p, $authorizationHeader));
$router->get('/api/admin/licenses/{id}/activity', fn (array $p) => $licenseController->listActivationHistory($p, $authorizationHeader));

// Customer-app-facing - no admin session, the license key is the credential.
$router->post('/api/activate', fn () => $activationController->activate($input));

try {
    $result = $router->dispatch($method, $path);
} catch (LicenseServerException $e) {
    $result = ['status' => $e->statusCode, 'body' => ['error' => $e->getMessage()]];
} catch (\Throwable $e) {
    error_log('[license-server] ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    $result = ['status' => 500, 'body' => ['error' => 'Internal server error.']];
}

http_response_code($result['status']);
header('Content-Type: application/json');
echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
