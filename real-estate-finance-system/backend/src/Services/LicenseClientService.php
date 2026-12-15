<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\LicenseStateRepository;
use App\Support\DeviceId;
use App\Support\HttpClient;

/**
 * The customer-app side of Part 8's activation flow. Calls the License
 * Server's public /api/activate endpoint with this installation's stable
 * device id, and caches the result - including the Part 9 signed license
 * token - locally so status() never needs a network round-trip.
 *
 * This class only stores what the server said; it does not itself decide
 * whether the cached license is still valid right now (expiry, device
 * match, revalidation grace period, clock rollback). That offline policy
 * decision is LicenseGuardService's job, evaluated fresh every time from
 * the stored signed token rather than trusted once and remembered as "ok".
 */
final class LicenseClientService
{
    public function __construct(
        private readonly LicenseStateRepository $state,
        private readonly string $licenseServerUrl,
        private readonly ?string $deviceIdPath = null,
    ) {
    }

    /** @return array<string,mixed> the local license_state row */
    public function status(): array
    {
        $existing = $this->state->get();
        if ($existing !== null) {
            return $existing;
        }

        return [
            'device_id' => DeviceId::get($this->deviceIdPath),
            'status' => 'not_activated',
            'license_key_last4' => null,
            'license_type' => null,
            'max_devices' => null,
            'active_device_count' => null,
            'expiry_date' => null,
            'revalidation_grace_days' => null,
            'signed_license' => null,
            'last_activated_at' => null,
            'last_checked_at' => null,
            'last_online_check_at' => null,
            'clock_ratchet_at' => null,
            'last_error' => null,
        ];
    }

    /** @return array<string,mixed> the local license_state row after activation */
    public function activate(string $licenseKey, ?string $deviceName): array
    {
        $licenseKey = trim($licenseKey);
        if ($licenseKey === '') {
            throw new LicenseClientException('A license key is required.', 422);
        }

        $deviceId = DeviceId::get($this->deviceIdPath);
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $response = HttpClient::postJson(rtrim($this->licenseServerUrl, '/') . '/activate', [
            'license_key' => $licenseKey,
            'device_id' => $deviceId,
            'device_name' => $deviceName,
        ]);

        if ($response['error'] !== null) {
            $this->state->upsert([
                'device_id' => $deviceId,
                'last_checked_at' => $now,
                'last_error' => 'Could not reach the license server: ' . $response['error'],
            ]);
            throw new LicenseClientException('Could not reach the license server. Check your internet connection and try again.', 503);
        }

        if ($response['status'] !== 200) {
            $message = $response['body']['error'] ?? 'License activation failed.';
            $this->state->upsert([
                'device_id' => $deviceId,
                'last_checked_at' => $now,
                'last_error' => $message,
            ]);
            throw new LicenseClientException($message, $response['status']);
        }

        $body = $response['body'];
        $this->state->upsert([
            'device_id' => $deviceId,
            'license_key_last4' => substr($licenseKey, -4),
            'license_type' => $body['license']['license_type'] ?? null,
            'status' => $body['license']['status'] ?? 'active',
            'max_devices' => $body['license']['max_devices'] ?? null,
            'active_device_count' => $body['active_device_count'] ?? null,
            'expiry_date' => $body['license']['expiry_date'] ?? null,
            'revalidation_grace_days' => $body['license']['revalidation_grace_days'] ?? null,
            'signed_license' => $body['signed_license'] ?? null,
            'last_activated_at' => $now,
            'last_checked_at' => $now,
            'last_online_check_at' => $now,
            'clock_ratchet_at' => $now,
            'last_error' => null,
        ]);

        return $this->state->get();
    }
}
