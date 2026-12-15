#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Runs against a throwaway database created and dropped by this script, so
 * it never touches the real realestate_license_server dev database.
 * Connection is read from env vars: MYSQL_HOST, MYSQL_PORT, MYSQL_USERNAME,
 * MYSQL_PASSWORD.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use LicenseServer\Database\MigrationRunner;
use LicenseServer\Database\MySQLConnection;
use LicenseServer\Repositories\CustomerRepository;
use LicenseServer\Repositories\LicenseAdminRepository;
use LicenseServer\Repositories\LicenseRepository;
use LicenseServer\Repositories\ProductRepository;
use LicenseServer\Services\AdminAuthService;
use LicenseServer\Services\CustomerService;
use LicenseServer\Services\LicenseService;
use LicenseServer\Services\LicenseServerException;
use LicenseServer\Support\LicenseKey;

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = (int) (getenv('MYSQL_PORT') ?: 3306);
$username = getenv('MYSQL_USERNAME') ?: 'root';
$password = getenv('MYSQL_PASSWORD') ?: '';
$database = 'rfms_license_phase7_smoke_' . bin2hex(random_bytes(4));

$admin = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new MySQLConnection($host, $port, $database, $username, $password);
    (new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

    $adminRepo = new LicenseAdminRepository($connection);
    $customerRepo = new CustomerRepository($connection);
    $productRepo = new ProductRepository($connection);
    $licenseRepo = new LicenseRepository($connection);

    $auth = new AdminAuthService($adminRepo, 'test-signing-secret');
    $customers = new CustomerService($customerRepo);
    $licenses = new LicenseService($licenseRepo, $customerRepo, $productRepo);

    // --- provider admin first-time setup ---
    assertTrue($auth->needsFirstTimeSetup(), 'Fresh license-server DB needs first-time setup');
    $providerAdmin = $auth->createFirstAdmin('provider', 'ProviderPass123!', 'Provider Owner');
    assertTrue(!$auth->needsFirstTimeSetup(), 'After setup, needsFirstTimeSetup is false');

    $login = $auth->login('provider', 'ProviderPass123!');
    assertTrue(is_string($login['token']) && $login['token'] !== '', 'Provider admin can log in and gets a token');

    // --- product seeded by migration 0007 ---
    $products = $productRepo->listAll();
    assertTrue(count($products) === 1 && $products[0]['code'] === 'realestate-finance', 'Default product was seeded by migration 0007');
    $productId = $products[0]['id'];

    // --- customer CRUD ---
    $customer = $customers->create('ABC Real Estate & Finance', 'owner@abc.example', '9876500000', null, null);
    assertTrue($customer['name'] === 'ABC Real Estate & Finance', 'Customer created');

    $updated = $customers->update($customer['id'], 'ABC Real Estate & Finance Pvt Ltd', 'owner@abc.example', '9876500000', 'Chennai', 'VIP customer');
    assertTrue($updated['name'] === 'ABC Real Estate & Finance Pvt Ltd' && $updated['address'] === 'Chennai', 'Customer update persists new fields');

    $found = $customers->search('ABC');
    assertTrue(count($found) === 1, 'Customer search finds the customer by partial name');

    try {
        $customers->findById('does-not-exist');
        assertTrue(false, 'findById on a missing customer throws 404');
    } catch (LicenseServerException $e) {
        assertTrue($e->statusCode === 404, 'findById on a missing customer throws 404');
    }

    // --- license generation ---
    $generated = $licenses->generate($customer['id'], $productId, 'perpetual', 3, null, null, $providerAdmin['id']);
    assertTrue(preg_match('/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $generated['plaintext_key']) === 1, 'Generated license key matches the XXXX-XXXX-XXXX-XXXX format');
    assertTrue($generated['license']['status'] === 'active', 'A freshly generated license defaults to active');
    assertTrue($generated['license']['max_devices'] === 3, 'max_devices is stored as requested');
    assertTrue(str_ends_with($generated['plaintext_key'], $generated['license']['license_key_last4']), 'license_key_last4 matches the tail of the plaintext key');

    $licenseId = $generated['license']['id'];

    // --- the plaintext key is never stored - only its hash is looked up ---
    $foundByHash = $licenseRepo->findByKeyHash(LicenseKey::hash($generated['plaintext_key']));
    assertTrue($foundByHash !== null && $foundByHash['id'] === $licenseId, 'License can be looked up by hashing the plaintext key (for Phase 8 activation)');
    assertTrue($licenseRepo->findByKeyHash(LicenseKey::hash('WRONG-WRONG-WRONG-WRONG')) === null, 'An unknown key hash finds nothing');

    // --- subscription requires expiry ---
    try {
        $licenses->generate($customer['id'], $productId, 'subscription', 3, null, null, $providerAdmin['id']);
        assertTrue(false, 'A subscription license without expiry_date is rejected');
    } catch (LicenseServerException $e) {
        assertTrue($e->statusCode === 422, 'A subscription license without expiry_date is rejected');
    }

    // --- status transitions ---
    $suspended = $licenses->setStatus($licenseId, 'suspended', $providerAdmin['id'], 'Customer requested pause');
    assertTrue($suspended['status'] === 'suspended', 'License can be suspended');

    $reactivated = $licenses->setStatus($licenseId, 'active', $providerAdmin['id'], null);
    assertTrue($reactivated['status'] === 'active', 'A suspended license can be reactivated');

    $revoked = $licenses->setStatus($licenseId, 'revoked', $providerAdmin['id'], 'Non-payment');
    assertTrue($revoked['status'] === 'revoked', 'License can be revoked');

    try {
        $licenses->setStatus($licenseId, 'active', $providerAdmin['id'], null);
        assertTrue(false, 'A revoked license cannot be changed further');
    } catch (LicenseServerException $e) {
        assertTrue($e->statusCode === 409, 'A revoked license cannot be changed further');
    }

    // --- activation history was logged for every transition ---
    $history = $licenses->listActivationHistory($licenseId);
    $actions = array_column($history, 'action');
    assertTrue(in_array('generated', $actions, true), 'Activation history includes "generated"');
    assertTrue(in_array('status_changed_to_suspended', $actions, true), 'Activation history includes the suspend transition');
    assertTrue(in_array('status_changed_to_revoked', $actions, true), 'Activation history includes the revoke transition');
    assertTrue(count($history) >= 4, 'Every lifecycle transition is recorded (generated + 3 status changes)');

    // --- devices list is empty until Phase 8 activation exists ---
    $devices = $licenses->listDevices($licenseId);
    assertTrue($devices === [], 'No devices exist yet - Phase 8 is what populates this');

    echo "\nAll Phase 7 license-server smoke tests passed.\n";
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `{$database}`");
}
