<?php

declare(strict_types=1);

namespace LicenseServer\Services;

use LicenseServer\Database\MySQLConnection;
use LicenseServer\Repositories\LicenseRepository;
use LicenseServer\Repositories\ProductRepository;
use LicenseServer\Support\LicenseKey;
use LicenseServer\Support\LicenseSigning;
use LicenseServer\Support\SigningKey;
use LicenseServer\Support\Uuid;
use Throwable;

/**
 * The customer-app-facing activation flow (Part 8-9). Unlike the admin API,
 * this has no session auth - the license key itself is the credential, the
 * same way a traditional product serial number works.
 *
 * Everything happens inside one transaction that takes a row lock on the
 * license (`SELECT ... FOR UPDATE`) before counting active devices, so two
 * simultaneous activation requests against a license with one free slot
 * cannot both read "1 free slot" and both insert - the second request's
 * SELECT blocks until the first's transaction commits or rolls back, then
 * sees the updated count. This is the concurrency guarantee Part 8 asks
 * for explicitly.
 *
 * The response also carries a signed payload (Part 9) the customer app can
 * verify entirely offline afterward, using only the embedded public key -
 * see LicenseSigning (sign, here) and the customer app's LicenseSignature
 * (verify, there) and LicenseGuardService (the policy built on top of it).
 */
final class ActivationService
{
    public function __construct(
        private readonly MySQLConnection $connection,
        private readonly LicenseRepository $licenses,
        private readonly ProductRepository $products,
        private readonly ?string $signingKeyPath = null,
    ) {
    }

    /**
     * @return array{license: array<string,mixed>, device: array<string,mixed>, active_device_count: int}
     */
    public function activate(string $plaintextLicenseKey, string $deviceId, ?string $deviceName): array
    {
        if (trim($deviceId) === '') {
            throw new LicenseServerException('device_id is required.', 422);
        }

        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            $license = $this->licenses->findByKeyHashForUpdate(LicenseKey::hash($plaintextLicenseKey));

            if ($license === null) {
                throw new LicenseServerException('Invalid license key.', 404);
            }
            if ($license['status'] !== 'active') {
                throw new LicenseServerException("This license is {$license['status']} and cannot activate devices.", 403);
            }
            if ($license['expiry_date'] !== null && $license['expiry_date'] < gmdate('Y-m-d')) {
                throw new LicenseServerException('This license has expired.', 403);
            }

            $now = gmdate('Y-m-d\TH:i:s\Z');
            $existingDevice = $this->licenses->findDeviceByDeviceId($license['id'], $deviceId);

            if ($existingDevice !== null && $existingDevice['status'] === 'active') {
                // Same device calling again - a revalidation check-in, not a
                // new activation. Does not touch the device count.
                $this->licenses->touchDeviceLastSeen($existingDevice['id'], $now);
                $this->licenses->logActivation($license['id'], 'device_revalidated', $deviceId, null, null);
                $deviceRowId = $existingDevice['id'];
            } else {
                $activeCount = $this->licenses->countActiveDevices($license['id']);
                if ($activeCount >= (int) $license['max_devices']) {
                    throw new LicenseServerException(
                        "Maximum device limit reached ({$license['max_devices']}). Deactivate another device first.",
                        409,
                    );
                }

                if ($existingDevice !== null) {
                    // A previously deactivated slot for this same device_id
                    // (e.g. reinstall on the same machine) - reactivate it
                    // rather than violate the (license_id, device_id) unique
                    // constraint with a fresh insert.
                    $this->licenses->reactivateDevice($existingDevice['id'], $deviceName, $now);
                    $this->licenses->logActivation($license['id'], 'device_reactivated', $deviceId, null, $deviceName);
                    $deviceRowId = $existingDevice['id'];
                } else {
                    $deviceRowId = Uuid::v4();
                    $this->licenses->insertDevice([
                        'id' => $deviceRowId,
                        'license_id' => $license['id'],
                        'device_id' => $deviceId,
                        'device_name' => $deviceName,
                        'status' => 'active',
                        'activated_at' => $now,
                        'last_seen_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $this->licenses->logActivation($license['id'], 'device_activated', $deviceId, null, $deviceName);
                }
            }

            $device = $this->licenses->findDeviceById($deviceRowId);
            $activeDeviceCount = $this->licenses->countActiveDevices($license['id']);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $product = $this->products->findById($license['product_id']);
        $issuedAt = gmdate('Y-m-d\TH:i:s\Z');

        $signedClaims = [
            'license_id' => $license['id'],
            'customer_id' => $license['customer_id'],
            'product_id' => $license['product_id'],
            'product_code' => $product['code'] ?? null,
            'device_id' => $deviceId,
            'license_type' => $license['license_type'],
            'max_devices' => (int) $license['max_devices'],
            'expiry_date' => $license['expiry_date'],
            'revalidation_grace_days' => $license['revalidation_grace_days'] !== null ? (int) $license['revalidation_grace_days'] : null,
            'issued_at' => $issuedAt,
        ];
        $signedLicense = LicenseSigning::sign($signedClaims, SigningKey::get($this->signingKeyPath));

        return [
            'license' => [
                'id' => $license['id'],
                'license_type' => $license['license_type'],
                'max_devices' => (int) $license['max_devices'],
                'expiry_date' => $license['expiry_date'],
                'revalidation_grace_days' => $signedClaims['revalidation_grace_days'],
                'status' => $license['status'],
            ],
            'device' => $device,
            'active_device_count' => $activeDeviceCount,
            'signed_license' => $signedLicense,
        ];
    }
}
