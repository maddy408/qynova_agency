#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\LicenseStateRepository;
use App\Services\LicenseGuardService;
use App\Support\DeviceId;

// A local, self-contained Ed25519 keypair - NOT the project's real signing
// key - so this test can sign its own fixtures without touching the live
// license-server at all. LicenseGuardService only ever needs the PUBLIC
// half, same as production.
$keypair = sodium_crypto_sign_keypair();
$publicKeyHex = sodium_bin2hex(sodium_crypto_sign_publickey($keypair));
$secretKeyHex = sodium_bin2hex(sodium_crypto_sign_secretkey($keypair));

function signTestToken(array $claims, string $secretKeyHex): string
{
    $encoded = rtrim(strtr(base64_encode(json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $signature = sodium_crypto_sign_detached($encoded, sodium_hex2bin($secretKeyHex));

    return $encoded . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
}

$dbPath = sys_get_temp_dir() . '/rfms_phase9_guard_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';
$deviceIdPath = sys_get_temp_dir() . '/rfms_phase9_guard_device_id_' . bin2hex(random_bytes(4));

$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$stateRepo = new LicenseStateRepository($connection);
$guard = new LicenseGuardService($stateRepo, $publicKeyHex, 'realestate-finance', $deviceIdPath);
$deviceId = DeviceId::get($deviceIdPath);
$now = gmdate('Y-m-d\TH:i:s\Z');

// --- never activated ---
$result = $guard->evaluate();
assertTrue($result['valid'] === false && $result['reason'] === 'not_activated', 'A never-activated install is invalid with reason not_activated');

// --- valid perpetual license ---
$validToken = signTestToken([
    'license_id' => 'lic-1', 'customer_id' => 'cust-1', 'product_id' => 'prod-1',
    'product_code' => 'realestate-finance', 'device_id' => $deviceId,
    'license_type' => 'perpetual', 'max_devices' => 3, 'expiry_date' => null,
    'revalidation_grace_days' => null, 'issued_at' => $now,
], $secretKeyHex);
$stateRepo->upsert(['device_id' => $deviceId, 'status' => 'active', 'signed_license' => $validToken, 'last_activated_at' => $now, 'last_online_check_at' => $now, 'clock_ratchet_at' => $now]);

$result = $guard->evaluate();
assertTrue($result['valid'] === true, 'A correctly signed perpetual license for this device is valid');
assertTrue($result['policy'] === 'perpetual_or_subscription', 'Perpetual license reports the correct policy label');

// --- tampered token: edit the signed payload, not the signature tail ---
// (flipping the signature's last base64url character can be flaky - its
// unused trailing bits are sometimes discarded on decode, leaving the
// bytes unchanged. Editing the payload always changes the signed message.)
[$encodedPayload, $sig] = explode('.', $validToken, 2);
$midpoint = (int) (strlen($encodedPayload) / 2);
$flippedChar = $encodedPayload[$midpoint] === 'a' ? 'b' : 'a';
$tampered = substr_replace($encodedPayload, $flippedChar, $midpoint, 1) . '.' . $sig;
$stateRepo->upsert(['signed_license' => $tampered]);
$result = $guard->evaluate();
assertTrue($result['valid'] === false && $result['reason'] === 'signature_invalid', 'A tampered signed_license is rejected with signature_invalid');

// --- restore valid token, then test device mismatch ---
$stateRepo->upsert(['signed_license' => $validToken]);
$wrongDeviceToken = signTestToken([
    'license_id' => 'lic-1', 'product_code' => 'realestate-finance',
    'device_id' => 'some-other-device-uuid', 'expiry_date' => null, 'revalidation_grace_days' => null,
], $secretKeyHex);
$stateRepo->upsert(['signed_license' => $wrongDeviceToken]);
$result = $guard->evaluate();
assertTrue($result['valid'] === false && $result['reason'] === 'device_mismatch', 'A signed license for a different device_id is rejected (copying the DB file elsewhere does not copy a valid license)');

// --- product mismatch ---
$wrongProductToken = signTestToken([
    'license_id' => 'lic-1', 'product_code' => 'some-other-product',
    'device_id' => $deviceId, 'expiry_date' => null, 'revalidation_grace_days' => null,
], $secretKeyHex);
$stateRepo->upsert(['signed_license' => $wrongProductToken]);
$result = $guard->evaluate();
assertTrue($result['valid'] === false && $result['reason'] === 'product_mismatch', 'A signed license for a different product is rejected');

// --- expired subscription ---
$expiredToken = signTestToken([
    'license_id' => 'lic-2', 'product_code' => 'realestate-finance', 'device_id' => $deviceId,
    'expiry_date' => '2020-01-01', 'revalidation_grace_days' => null,
], $secretKeyHex);
$stateRepo->upsert(['signed_license' => $expiredToken]);
$result = $guard->evaluate();
assertTrue($result['valid'] === false && $result['reason'] === 'expired', 'An expired subscription license is rejected');

// --- not-yet-expired subscription ---
$futureDate = gmdate('Y-m-d', strtotime('+30 days'));
$validSubToken = signTestToken([
    'license_id' => 'lic-3', 'product_code' => 'realestate-finance', 'device_id' => $deviceId,
    'expiry_date' => $futureDate, 'revalidation_grace_days' => null,
], $secretKeyHex);
$stateRepo->upsert(['signed_license' => $validSubToken]);
$result = $guard->evaluate();
assertTrue($result['valid'] === true && $result['expiry_date'] === $futureDate, 'A not-yet-expired subscription license is valid and reports its expiry_date');

// --- periodic revalidation: within grace period ---
$revalToken = signTestToken([
    'license_id' => 'lic-4', 'product_code' => 'realestate-finance', 'device_id' => $deviceId,
    'expiry_date' => null, 'revalidation_grace_days' => 7,
], $secretKeyHex);
$twoDaysAgo = gmdate('Y-m-d\TH:i:s\Z', strtotime('-2 days'));
$stateRepo->upsert(['signed_license' => $revalToken, 'last_online_check_at' => $twoDaysAgo]);
$result = $guard->evaluate();
assertTrue($result['valid'] === true, 'Within the revalidation grace period, the license stays valid offline');
assertTrue($result['days_until_revalidation'] === 5, 'days_until_revalidation correctly counts down (7-day grace, checked in 2 days ago -> 5 days left)');
assertTrue($result['grace_period_ending_soon'] === false, 'Not yet within the "ending soon" warning window');

// --- periodic revalidation: grace period exceeded ---
$tenDaysAgo = gmdate('Y-m-d\TH:i:s\Z', strtotime('-10 days'));
$stateRepo->upsert(['last_online_check_at' => $tenDaysAgo]);
$result = $guard->evaluate();
assertTrue($result['valid'] === false && $result['reason'] === 'revalidation_required', 'Once the revalidation grace period is exceeded, the license is invalid until the next online check-in');

// --- grace period ending soon warning ---
$sixDaysAgo = gmdate('Y-m-d\TH:i:s\Z', strtotime('-6 days'));
$stateRepo->upsert(['last_online_check_at' => $sixDaysAgo]);
$result = $guard->evaluate();
assertTrue($result['valid'] === true, 'Still within a 7-day grace period at 6 days elapsed');
assertTrue($result['grace_period_ending_soon'] === true, 'grace_period_ending_soon flips on inside the warning window so the UI can nudge the user to go online');

// --- clock rollback detection ---
$stateRepo->upsert(['signed_license' => $validToken, 'revalidation_grace_days' => null]);
$futureRatchet = gmdate('Y-m-d\TH:i:s\Z', time() + (365 * 86400)); // simulate this install having seen a much later date before
$stateRepo->upsert(['clock_ratchet_at' => $futureRatchet]);
$result = $guard->evaluate();
assertTrue($result['valid'] === false && $result['reason'] === 'clock_rollback_detected', 'A system clock that appears to have been wound back relative to this install\'s own history is detected and rejected');

unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');
@unlink($deviceIdPath);

echo "\nAll Phase 9 license guard smoke tests passed.\n";
