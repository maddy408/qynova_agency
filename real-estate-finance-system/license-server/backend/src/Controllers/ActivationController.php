<?php

declare(strict_types=1);

namespace LicenseServer\Controllers;

use LicenseServer\Services\ActivationService;
use LicenseServer\Services\LicenseServerException;

final class ActivationController
{
    public function __construct(private readonly ActivationService $activation)
    {
    }

    /** @param array<string,mixed> $input */
    public function activate(array $input): array
    {
        $licenseKey = trim((string) ($input['license_key'] ?? ''));
        $deviceId = trim((string) ($input['device_id'] ?? ''));
        $deviceName = isset($input['device_name']) ? trim((string) $input['device_name']) : null;
        $deviceName = $deviceName === '' ? null : $deviceName;

        if ($licenseKey === '') {
            throw new LicenseServerException('license_key is required.', 422);
        }

        $result = $this->activation->activate($licenseKey, $deviceId, $deviceName);

        return ['status' => 200, 'body' => $result];
    }
}
