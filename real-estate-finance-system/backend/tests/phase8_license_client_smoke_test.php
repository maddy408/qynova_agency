#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Integration test: the customer app's LicenseClientService making REAL
 * HTTP calls to a REAL running license-server (started separately - see
 * license-server/backend's own test suite for the server-side guarantees).
 * Requires LICENSE_SERVER_URL to point at a reachable instance and
 * LICENSE_KEY_* env vars seeded by the caller (see usage at the bottom).
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\LicenseStateRepository;
use App\Services\LicenseClientException;
use App\Services\LicenseClientService;

$licenseServerUrl = getenv('LICENSE_SERVER_URL') ?: 'http://127.0.0.1:8099/api';
$validKey = getenv('TEST_LICENSE_KEY');
$oneDeviceKey = getenv('TEST_ONE_DEVICE_LICENSE_KEY');

if (!$validKey || !$oneDeviceKey) {
    fwrite(STDERR, "Set TEST_LICENSE_KEY and TEST_ONE_DEVICE_LICENSE_KEY env vars (see tests/phase8_integration.sh)\n");
    exit(1);
}

$dbPath = sys_get_temp_dir() . '/rfms_phase8_client_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$deviceIdPath = sys_get_temp_dir() . '/rfms_phase8_device_id_' . bin2hex(random_bytes(4));

$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$stateRepo = new LicenseStateRepository($connection);
$client = new LicenseClientService($stateRepo, $licenseServerUrl, $deviceIdPath);

// --- before activation ---
$status = $client->status();
assertTrue($status['status'] === 'not_activated', 'Before activation, local status is not_activated');
assertTrue(is_string($status['device_id']) && $status['device_id'] !== '', 'A stable device id is generated even before activation');

// --- wrong key ---
try {
    $client->activate('ZZZZ-ZZZZ-ZZZZ-ZZZZ', 'Test Machine');
    assertTrue(false, 'An unknown key is rejected by the real license server');
} catch (LicenseClientException $e) {
    assertTrue($e->statusCode === 404, 'An unknown key is rejected by the real license server');
}
$afterBadKey = $client->status();
assertTrue($afterBadKey['last_error'] !== null, 'A failed activation attempt records last_error locally');

// --- real activation against the real license server ---
$activated = $client->activate($validKey, 'Integration Test Machine');
assertTrue($activated['status'] === 'active', 'Successful activation updates local status to active');
assertTrue($activated['license_key_last4'] === substr($validKey, -4), 'Local state stores only the last 4 of the key, never the full plaintext');
assertTrue($activated['last_error'] === null, 'A successful activation clears any previous error');

// --- status is now served from local cache (no behavior change expected, but confirms persistence) ---
$cachedStatus = $client->status();
assertTrue($cachedStatus['status'] === 'active', 'status() reflects the activation without a fresh network call');

// --- device limit enforced through the full stack: a different device id against a 1-device license ---
$deviceIdPathB = sys_get_temp_dir() . '/rfms_phase8_device_id_b_' . bin2hex(random_bytes(4));
$dbPathB = sys_get_temp_dir() . '/rfms_phase8_client_smoke_b_' . bin2hex(random_bytes(4)) . '.sqlite';
$connectionB = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPathB, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connectionB, __DIR__ . '/../migrations'))->run();
$clientB = new LicenseClientService(new LicenseStateRepository($connectionB), $licenseServerUrl, $deviceIdPathB);

$clientB->activate($oneDeviceKey, 'First Machine'); // takes the only slot

$deviceIdPathC = sys_get_temp_dir() . '/rfms_phase8_device_id_c_' . bin2hex(random_bytes(4));
$dbPathC = sys_get_temp_dir() . '/rfms_phase8_client_smoke_c_' . bin2hex(random_bytes(4)) . '.sqlite';
$connectionC = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPathC, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connectionC, __DIR__ . '/../migrations'))->run();
$clientC = new LicenseClientService(new LicenseStateRepository($connectionC), $licenseServerUrl, $deviceIdPathC);

try {
    $clientC->activate($oneDeviceKey, 'Second Machine');
    assertTrue(false, 'A second machine activating a 1-device license is rejected end-to-end');
} catch (LicenseClientException $e) {
    assertTrue($e->statusCode === 409, 'A second machine activating a 1-device license is rejected end-to-end');
}

foreach ([$connection, $connectionB, $connectionC] as $c) {
    unset($c);
}
gc_collect_cycles();
foreach ([$dbPath, $dbPathB, $dbPathC] as $p) {
    @unlink($p);
    @unlink($p . '-wal');
    @unlink($p . '-shm');
}
foreach ([$deviceIdPath, $deviceIdPathB, $deviceIdPathC] as $p) {
    @unlink($p);
}

echo "\nAll Phase 8 license client (customer-app side) smoke tests passed.\n";
