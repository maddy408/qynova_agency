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
use LicenseServer\Support\LicenseSigning;
use LicenseServer\Support\SigningKey;

// Verifies a signed token the same way the customer app's independent
// App\Support\LicenseSignature class does, using ONLY the public key - this
// test never touches the private key for verification, proving the public
// half really is sufficient and the private half really is necessary.
function verifyToken(string $token, string $publicKeyHex): ?array
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) {
        return null;
    }
    [$encoded, $sigEncoded] = $parts;
    $signature = base64_decode(strtr($sigEncoded, '-_', '+/'));
    $publicKey = sodium_hex2bin($publicKeyHex);
    if (!sodium_crypto_sign_verify_detached($signature, $encoded, $publicKey)) {
        return null;
    }
    $json = base64_decode(strtr($encoded, '-_', '+/'));
    $claims = json_decode($json, true);

    return is_array($claims) ? $claims : null;
}

$host = getenv('MYSQL_HOST') ?: '127.0.0.1';
$port = (int) (getenv('MYSQL_PORT') ?: 3306);
$username = getenv('MYSQL_USERNAME') ?: 'root';
$password = getenv('MYSQL_PASSWORD') ?: '';
$database = 'rfms_license_phase9_smoke_' . bin2hex(random_bytes(4));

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

    $admin = $adminAuth->createFirstAdmin('seed_admin', 'SeedAdminPass123!', 'Seed Admin');
    $customer = $customers->create('Signature Test Customer', null, null, null, null);
    $productId = $productRepo->listAll()[0]['id'];
    $productCode = $productRepo->listAll()[0]['code'];

    $gen = $licenses->generate($customer['id'], $productId, 'subscription', 3, '2030-01-01', 30, $admin['id']);
    $result = $activation->activate($gen['plaintext_key'], 'sig-test-device', 'Signature Test Machine');

    assertTrue(isset($result['signed_license']) && is_string($result['signed_license']), 'Activation response includes a signed_license token');
    assertTrue(str_contains($result['signed_license'], '.'), 'Signed token has the expected two-part shape');

    $publicKeyHex = sodium_bin2hex(sodium_crypto_sign_publickey_from_secretkey(sodium_hex2bin(SigningKey::get())));
    $claims = verifyToken($result['signed_license'], $publicKeyHex);

    assertTrue($claims !== null, 'The signed token verifies against the real public key');
    assertTrue($claims['license_id'] === $gen['license']['id'], 'Signed claims carry the correct license_id');
    assertTrue($claims['customer_id'] === $customer['id'], 'Signed claims carry the correct customer_id');
    assertTrue($claims['device_id'] === 'sig-test-device', 'Signed claims carry the correct device_id');
    assertTrue($claims['product_code'] === $productCode, 'Signed claims carry the correct product_code');
    assertTrue($claims['expiry_date'] === '2030-01-01', 'Signed claims carry the correct expiry_date');
    assertTrue($claims['revalidation_grace_days'] === 30, 'Signed claims carry the correct revalidation_grace_days');

    // --- tamper detection: editing the signed payload invalidates the signature ---
    // (flipping a character in the *signature* portion instead would be
    // flaky - a base64url trailing character can sometimes decode to the
    // same bytes, since the last partial group's unused bits are simply
    // discarded. Editing the payload always changes the signed message.)
    [$encodedPayload, $sig] = explode('.', $result['signed_license'], 2);
    $midpoint = (int) (strlen($encodedPayload) / 2);
    $flippedChar = $encodedPayload[$midpoint] === 'a' ? 'b' : 'a';
    $tamperedPayload = substr_replace($encodedPayload, $flippedChar, $midpoint, 1);
    $tampered = $tamperedPayload . '.' . $sig;
    assertTrue(verifyToken($tampered, $publicKeyHex) === null, 'A tampered signed token fails verification');

    // --- a signature made with a DIFFERENT keypair never verifies against this public key ---
    $otherKeypair = LicenseSigning::generateKeypair();
    $forgedToken = LicenseSigning::sign(['license_id' => 'forged', 'device_id' => 'sig-test-device'], $otherKeypair['secret']);
    assertTrue(verifyToken($forgedToken, $publicKeyHex) === null, 'A token signed with a different private key is rejected');

    // --- perpetual license (no expiry, no revalidation policy) signs with nulls, not omitted keys ---
    $genPerpetual = $licenses->generate($customer['id'], $productId, 'perpetual', 1, null, null, $admin['id']);
    $resultPerpetual = $activation->activate($genPerpetual['plaintext_key'], 'sig-test-device-2', null);
    $claimsPerpetual = verifyToken($resultPerpetual['signed_license'], $publicKeyHex);
    assertTrue($claimsPerpetual['expiry_date'] === null, 'A perpetual license signs expiry_date as null');
    assertTrue($claimsPerpetual['revalidation_grace_days'] === null, 'A license with no revalidation policy signs that field as null');

    echo "\nAll Phase 9 signing smoke tests passed.\n";
} finally {
    $adminPdo->exec("DROP DATABASE IF EXISTS `{$database}`");
}
