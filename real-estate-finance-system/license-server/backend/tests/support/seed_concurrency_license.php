#!/usr/bin/env php
<?php

declare(strict_types=1);

// Creates one admin, one customer, and a 3-device license on the DB named
// by MYSQL_* env vars, then prints the plaintext key (and nothing else)
// to stdout for the calling shell script to capture.

require __DIR__ . '/../../vendor/autoload.php';

use LicenseServer\Database\MySQLConnection;
use LicenseServer\Repositories\CustomerRepository;
use LicenseServer\Repositories\LicenseAdminRepository;
use LicenseServer\Repositories\LicenseRepository;
use LicenseServer\Repositories\ProductRepository;
use LicenseServer\Services\AdminAuthService;
use LicenseServer\Services\CustomerService;
use LicenseServer\Services\LicenseService;

$connection = new MySQLConnection(
    getenv('MYSQL_HOST'),
    (int) getenv('MYSQL_PORT'),
    getenv('MYSQL_DATABASE'),
    getenv('MYSQL_USERNAME'),
    getenv('MYSQL_PASSWORD'),
    'utf8mb4',
);

$adminRepo = new LicenseAdminRepository($connection);
$customerRepo = new CustomerRepository($connection);
$productRepo = new ProductRepository($connection);
$licenseRepo = new LicenseRepository($connection);

$adminAuth = new AdminAuthService($adminRepo, 'concurrency-test-secret');
$admin = $adminAuth->createFirstAdmin('seed', 'SeedPass123!', 'Seed');

$customers = new CustomerService($customerRepo);
$licenses = new LicenseService($licenseRepo, $customerRepo, $productRepo);

$customer = $customers->create('Concurrency Test Customer', null, null, null, null);
$productId = $productRepo->listAll()[0]['id'];

$generated = $licenses->generate($customer['id'], $productId, 'perpetual', 3, null, null, $admin['id']);

fwrite(STDOUT, $generated['plaintext_key']);
