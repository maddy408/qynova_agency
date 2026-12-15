<?php

declare(strict_types=1);

namespace LicenseServer\Services;

use LicenseServer\Repositories\CustomerRepository;
use LicenseServer\Repositories\LicenseRepository;
use LicenseServer\Repositories\ProductRepository;
use LicenseServer\Support\LicenseKey;
use LicenseServer\Support\Uuid;

final class LicenseService
{
    private const LICENSE_TYPES = ['perpetual', 'subscription'];
    private const STATUSES = ['active', 'suspended', 'revoked'];

    public function __construct(
        private readonly LicenseRepository $licenses,
        private readonly CustomerRepository $customers,
        private readonly ProductRepository $products,
    ) {
    }

    /**
     * @return array{license: array<string,mixed>, plaintext_key: string} the
     *   plaintext key is returned ONCE here and never persisted or
     *   retrievable again - the admin must hand it to the customer now.
     */
    public function generate(
        string $customerId,
        string $productId,
        string $licenseType,
        int $maxDevices,
        ?string $expiryDate,
        ?int $revalidationGraceDays,
        string $performedBy,
    ): array {
        if ($this->customers->findById($customerId) === null) {
            throw new LicenseServerException('Customer not found.', 404);
        }
        if ($this->products->findById($productId) === null) {
            throw new LicenseServerException('Product not found.', 404);
        }
        if (!in_array($licenseType, self::LICENSE_TYPES, true)) {
            throw new LicenseServerException('license_type must be "perpetual" or "subscription".', 422);
        }
        if ($maxDevices < 1) {
            throw new LicenseServerException('max_devices must be at least 1.', 422);
        }
        if ($licenseType === 'subscription' && !$expiryDate) {
            throw new LicenseServerException('A subscription license requires an expiry_date.', 422);
        }
        if ($revalidationGraceDays !== null && $revalidationGraceDays < 1) {
            throw new LicenseServerException('revalidation_grace_days must be at least 1 when set.', 422);
        }

        $plaintextKey = LicenseKey::generate();
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $licenseId = Uuid::v4();

        $this->licenses->insert([
            'id' => $licenseId,
            'customer_id' => $customerId,
            'product_id' => $productId,
            'license_key_hash' => LicenseKey::hash($plaintextKey),
            'license_key_last4' => substr($plaintextKey, -4),
            'license_type' => $licenseType,
            'max_devices' => $maxDevices,
            'expiry_date' => $expiryDate,
            'revalidation_grace_days' => $revalidationGraceDays,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->licenses->logActivation($licenseId, 'generated', null, $performedBy, "max_devices={$maxDevices}");

        return ['license' => $this->licenses->findById($licenseId), 'plaintext_key' => $plaintextKey];
    }

    public function findById(string $id): array
    {
        $license = $this->licenses->findById($id);
        if ($license === null) {
            throw new LicenseServerException('License not found.', 404);
        }

        return $license;
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query): array
    {
        return $this->licenses->search($query);
    }

    public function setStatus(string $id, string $status, string $performedBy, ?string $notes): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new LicenseServerException('status must be one of: ' . implode(', ', self::STATUSES), 422);
        }

        $license = $this->findById($id);

        if ($license['status'] === 'revoked') {
            throw new LicenseServerException('A revoked license cannot be changed further - it is permanent. Issue a new license instead.', 409);
        }

        if ($license['status'] === $status) {
            return $license;
        }

        $this->licenses->updateStatus($id, $status, gmdate('Y-m-d\TH:i:s\Z'));
        $this->licenses->logActivation($id, "status_changed_to_{$status}", null, $performedBy, $notes);

        return $this->findById($id);
    }

    public function updateDetails(string $id, int $maxDevices, ?string $expiryDate, ?int $revalidationGraceDays, string $performedBy): array
    {
        if ($maxDevices < 1) {
            throw new LicenseServerException('max_devices must be at least 1.', 422);
        }
        if ($revalidationGraceDays !== null && $revalidationGraceDays < 1) {
            throw new LicenseServerException('revalidation_grace_days must be at least 1 when set.', 422);
        }

        $license = $this->findById($id);
        if ($license['status'] === 'revoked') {
            throw new LicenseServerException('A revoked license cannot be changed.', 409);
        }

        $this->licenses->updateDetails($id, $maxDevices, $expiryDate, $revalidationGraceDays, gmdate('Y-m-d\TH:i:s\Z'));
        $this->licenses->logActivation($id, 'details_updated', null, $performedBy, "max_devices={$maxDevices}, expiry_date=" . ($expiryDate ?? 'none'));

        return $this->findById($id);
    }

    /** @return list<array<string,mixed>> */
    public function listDevices(string $licenseId): array
    {
        $this->findById($licenseId); // 404s if missing

        return $this->licenses->listDevices($licenseId);
    }

    /** @return list<array<string,mixed>> */
    public function listActivationHistory(string $licenseId): array
    {
        $this->findById($licenseId);

        return $this->licenses->listActivationHistory($licenseId);
    }

    public function deactivateDevice(string $licenseId, string $deviceRowId, string $performedBy): array
    {
        $this->findById($licenseId);

        $device = $this->licenses->findDevice($licenseId, $deviceRowId);
        if ($device === null) {
            throw new LicenseServerException('Device not found on this license.', 404);
        }

        $this->licenses->setDeviceStatus($deviceRowId, 'deactivated', gmdate('Y-m-d\TH:i:s\Z'));
        $this->licenses->logActivation($licenseId, 'device_deactivated', $device['device_id'], $performedBy, null);

        return $this->licenses->findDevice($licenseId, $deviceRowId);
    }
}
