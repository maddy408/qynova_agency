<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\LicenseStateRepository;
use App\Support\DeviceId;
use App\Support\QynovaLicenseFile;

/**
 * A second, independent way to activate this installation, alongside the
 * existing network-based LicenseClientService::activate(). That path
 * needs this computer to reach a running License Server over HTTP - fine
 * when one is deployed and reachable, but a real source of pain for a
 * pendrive/offline install with no server to call (see the Chit Fund
 * Manager sibling app, which only ever used this simpler model).
 *
 * Here, the provider signs a small license file OFFLINE using the Qynova
 * license generator tool and sends it to the customer out-of-band (email,
 * WhatsApp, a pendrive) - no network call happens at activation time at
 * all. The file already lists every device_id it authorizes (the
 * generator's own "add-device" step), so importing it is a pure local
 * verify-and-store operation.
 *
 * Both activation methods write into the same license_state row and are
 * evaluated by LicenseGuardService - a row has either signed_license
 * (network-activated) or raw_license_file (offline import) populated,
 * and the guard re-verifies whichever one is present from scratch on
 * every check, exactly the same "never trust a cached verdict" policy
 * the network path already uses.
 */
final class LicenseFileImportService
{
    public function __construct(
        private readonly LicenseStateRepository $state,
        private readonly string $publicKeyHex,
        private readonly ?string $deviceIdPath = null,
    ) {
    }

    /** @return array<string,mixed> the local license_state row after import */
    public function importLicenseFile(string $fileContents): array
    {
        $payload = QynovaLicenseFile::verify($fileContents, $this->publicKeyHex);
        if ($payload === null) {
            throw new BusinessException('This does not look like a valid license file, or its signature could not be verified.', 422);
        }

        if (($payload['status'] ?? null) !== 'active') {
            throw new BusinessException('This license is ' . ($payload['status'] ?? 'inactive') . ' and cannot be used.', 422);
        }

        $deviceId = DeviceId::get($this->deviceIdPath);
        $authorizedDevices = is_array($payload['authorized_devices'] ?? null) ? $payload['authorized_devices'] : [];
        $thisDeviceAuthorized = false;
        foreach ($authorizedDevices as $device) {
            if (($device['device_id'] ?? null) === $deviceId) {
                $thisDeviceAuthorized = true;
                break;
            }
        }

        if (!$thisDeviceAuthorized) {
            throw new BusinessException(
                "This device (ID: {$deviceId}) is not authorized on this license. " .
                'Send this device ID to your provider to have it added, then import the reissued file.',
                422
            );
        }

        if (($payload['expiry_date'] ?? null) !== null && $payload['expiry_date'] < gmdate('Y-m-d')) {
            throw new BusinessException('This license has expired.', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->state->upsert([
            'device_id' => $deviceId,
            'license_key_last4' => substr((string) ($payload['license_key'] ?? ''), -4),
            'license_type' => $payload['license_type'] ?? null,
            'status' => 'active',
            'max_devices' => $payload['max_devices'] ?? null,
            'active_device_count' => count($authorizedDevices),
            'expiry_date' => $payload['expiry_date'] ?? null,
            // Clearing signed_license: an offline file import supersedes any
            // earlier network-activated state for this install, the same
            // way re-activating with a different key would.
            'signed_license' => null,
            'revalidation_grace_days' => null,
            'raw_license_file' => $fileContents,
            'last_activated_at' => $now,
            'last_checked_at' => $now,
            'last_online_check_at' => null,
            'last_error' => null,
        ]);

        return $this->state->get();
    }
}
