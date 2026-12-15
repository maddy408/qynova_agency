#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Integration test against the REAL running license-server: activates a
 * real license, confirms LicenseGuardService (using the project's real
 * committed public key) verifies it, then proves the honest limitation
 * Part 9 asks to be documented rather than hidden: suspending the license
 * server-side does NOT invalidate an already-cached offline license until
 * the next successful online check-in. See tests/phase9_integration.sh for
 * how the fixtures are seeded.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\LicenseStateRepository;
use App\Services\LicenseClientException;
use App\Services\LicenseClientService;
use App\Services\LicenseGuardService;

$licenseServerUrl = getenv('LICENSE_SERVER_URL') ?: 'http://127.0.0.1:8099/api';
$adminUrl = getenv('LICENSE_ADMIN_URL') ?: 'http://127.0.0.1:8099/api/admin';
$adminToken = getenv('LICENSE_ADMIN_TOKEN');
$validKey = getenv('TEST_LICENSE_KEY');
$licenseId = getenv('TEST_LICENSE_ID');

if (!$validKey || !$adminToken || !$licenseId) {
    fwrite(STDERR, "Set TEST_LICENSE_KEY, TEST_LICENSE_ID, LICENSE_ADMIN_TOKEN (see tests/phase9_integration.sh)\n");
    exit(1);
}

$publicKeyHex = require __DIR__ . '/../config/license_public_key.php';
$productCode = 'realestate-finance';

$dbPath = sys_get_temp_dir() . '/rfms_phase9_guard_integration_' . bin2hex(random_bytes(4)) . '.sqlite';
$deviceIdPath = sys_get_temp_dir() . '/rfms_phase9_guard_integration_device_' . bin2hex(random_bytes(4));

$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$stateRepo = new LicenseStateRepository($connection);
$client = new LicenseClientService($stateRepo, $licenseServerUrl, $deviceIdPath);
$guard = new LicenseGuardService($stateRepo, $publicKeyHex, $productCode, $deviceIdPath);

// --- real activation against the real server, using the real embedded public key ---
$client->activate($validKey, 'Phase 9 Integration Machine');
$result = $guard->evaluate();
assertTrue($result['valid'] === true, 'A real activation against the live license-server verifies against this repo\'s committed public key');

// --- admin suspends the license server-side ---
$ch = curl_init("{$adminUrl}/licenses/{$licenseId}/status");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode(['status' => 'suspended', 'notes' => 'Phase 9 integration test']),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$adminToken}"],
]);
$suspendResponse = curl_exec($ch);
$suspendStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assertTrue($suspendStatus === 200, 'Admin successfully suspends the license server-side (setup step, not the thing under test)');

// --- the already-cached offline license is UNCHANGED - this is the honest, documented limitation ---
$resultAfterSuspend = $guard->evaluate();
assertTrue($resultAfterSuspend['valid'] === true, 'An offline install keeps trusting its cached signed license even after a remote suspend - remote revocation cannot reach a computer that never asks again (Part 9\'s documented limitation, proven rather than assumed)');

// --- but the NEXT online check-in (re-activation / revalidation ping) is rejected ---
try {
    $client->activate($validKey, 'Phase 9 Integration Machine');
    assertTrue(false, 'A fresh online check-in against a now-suspended license is rejected');
} catch (LicenseClientException $e) {
    assertTrue($e->statusCode === 403, 'A fresh online check-in against a now-suspended license is rejected');
}

unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
@unlink($deviceIdPath);

echo "\nAll Phase 9 license guard integration tests passed.\n";
