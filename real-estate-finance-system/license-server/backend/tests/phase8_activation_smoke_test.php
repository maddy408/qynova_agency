#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use LicenseServer\Database\MigrationRunner;
use LicenseServer\Database\MySQLConnection;
use LicenseServer\Repositories\CustomerRepository;
use LicenseServer\Repositories\LicenseAdminRepository;
use LicenseServer\Repositories\LicenseRepository;
use LicenseServer\Repositories\ProductRepository;
use LicenseServer\Services\ActivationService;
use LicenseServer\Services\AdminAuthService;
use LicenseServer\Services\CustomerService;
use LicenseServer\Services\LicenseService;
use LicenseServer\Services\LicenseServerException;

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = (int) (getenv('MYSQL_PORT') ?: 3306);
$username = getenv('MYSQL_USERNAME') ?: 'root';
$password = getenv('MYSQL_PASSWORD') ?: '';
$database = 'rfms_license_phase8_smoke_' . bin2hex(random_bytes(4));

$adminPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$adminPdo->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new MySQLConnection($host, $port, $database, $username, $password);
    (new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

    $customerRepo = new CustomerRepository($connection);
    $productRepo = new ProductRepository($connection);
    $licenseRepo = new LicenseRepository($connection);
    $adminRepo = new LicenseAdminRepository($connection);

    $customers = new CustomerService($customerRepo);
    $licenses = new LicenseService($licenseRepo, $customerRepo, $productRepo);
    $activation = new ActivationService($connection, $licenseRepo, $productRepo);
    $adminAuth = new AdminAuthService($adminRepo, 'test-signing-secret');

    $seedAdmin = $adminAuth->createFirstAdmin('seed_admin', 'SeedAdminPass123!', 'Seed Admin');
    $performedBy = $seedAdmin['id'];

    $customer = $customers->create('XYZ Finance', null, null, null, null);
    $productId = $productRepo->listAll()[0]['id'];

    // --- wrong key is rejected ---
    try {
        $activation->activate('ZZZZ-ZZZZ-ZZZZ-ZZZZ', 'device-1', 'Office PC');
        assertTrue(false, 'An unknown license key is rejected');
    } catch (LicenseServerException $e) {
        assertTrue($e->statusCode === 404, 'An unknown license key is rejected');
    }

    // --- fill a 2-device license to capacity ---
    $gen = $licenses->generate($customer['id'], $productId, 'perpetual', 2, null, null, $performedBy);
    $key = $gen['plaintext_key'];

    $r1 = $activation->activate($key, 'device-1', 'Office PC');
    assertTrue($r1['active_device_count'] === 1, 'First device activates, count is 1');

    $r2 = $activation->activate($key, 'device-2', 'Home PC');
    assertTrue($r2['active_device_count'] === 2, 'Second device activates, count is 2');

    try {
        $activation->activate($key, 'device-3', 'Laptop');
        assertTrue(false, 'A third device on a 2-device license is rejected');
    } catch (LicenseServerException $e) {
        assertTrue($e->statusCode === 409, 'A third device on a 2-device license is rejected');
    }

    // --- calling activate again with an already-active device is a revalidation ping, not a new slot ---
    $r1again = $activation->activate($key, 'device-1', 'Office PC');
    assertTrue($r1again['active_device_count'] === 2, 'Re-activating an already-active device does not consume another slot');
    assertTrue($r1again['device']['id'] === $r1['device']['id'], 'Re-activation returns the same device row');

    // --- admin deactivates device-2, freeing a slot for a brand new device ---
    $devices = $licenses->listDevices($gen['license']['id']);
    $device2Row = current(array_filter($devices, fn ($d) => $d['device_id'] === 'device-2'));
    $licenses->deactivateDevice($gen['license']['id'], $device2Row['id'], $performedBy);

    $r3 = $activation->activate($key, 'device-3', 'Laptop');
    assertTrue($r3['active_device_count'] === 2, 'After deactivating device-2, a new device-3 can take the freed slot');

    // --- reinstalling on a device that was previously deactivated reactivates its row (no unique-constraint error) ---
    $licenses->deactivateDevice($gen['license']['id'], $r3['device']['id'], $performedBy);
    $r3reinstall = $activation->activate($key, 'device-3', 'Laptop (reinstalled)');
    assertTrue($r3reinstall['device']['id'] === $r3['device']['id'], 'Reinstalling on the same device_id reuses its row instead of erroring');
    assertTrue($r3reinstall['device']['status'] === 'active', 'The reused device row is active again');

    // --- suspended/revoked licenses reject activation ---
    $licenses->setStatus($gen['license']['id'], 'suspended', $performedBy, null);
    try {
        $activation->activate($key, 'device-4', 'New PC');
        assertTrue(false, 'A suspended license rejects activation');
    } catch (LicenseServerException $e) {
        assertTrue($e->statusCode === 403, 'A suspended license rejects activation');
    }

    // --- expired license rejects activation ---
    $expiring = $licenses->generate($customer['id'], $productId, 'subscription', 3, '2020-01-01', null, $performedBy);
    try {
        $activation->activate($expiring['plaintext_key'], 'device-1', null);
        assertTrue(false, 'An expired license rejects activation');
    } catch (LicenseServerException $e) {
        assertTrue($e->statusCode === 403, 'An expired license rejects activation');
    }

    // --- device shows up in the admin "View Devices" listing ---
    $finalDevices = $licenses->listDevices($gen['license']['id']);
    $activeDeviceIds = array_column(array_filter($finalDevices, fn ($d) => $d['status'] === 'active'), 'device_id');
    sort($activeDeviceIds);
    assertTrue($activeDeviceIds === ['device-1', 'device-3'], 'Admin device listing reflects exactly the currently-active devices');

    echo "\nAll Phase 8 activation smoke tests passed.\n";
} finally {
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$database}`");
}
