<?php

declare(strict_types=1);

namespace LicenseServer\Controllers;

use LicenseServer\Middleware\AdminAuthMiddleware;
use LicenseServer\Services\AdminAuthService;
use LicenseServer\Services\LicenseService;

final class LicenseController
{
    public function __construct(
        private readonly LicenseService $licenses,
        private readonly AdminAuthService $auth,
    ) {
    }

    public function search(array $query, ?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['licenses' => $this->licenses->search($query['q'] ?? null)]];
    }

    public function show(array $params, ?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['license' => $this->licenses->findById($params['id'])]];
    }

    public function generate(array $input, ?string $authorizationHeader): array
    {
        $claims = AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        $result = $this->licenses->generate(
            (string) ($input['customer_id'] ?? ''),
            (string) ($input['product_id'] ?? ''),
            (string) ($input['license_type'] ?? 'perpetual'),
            (int) ($input['max_devices'] ?? 3),
            $this->nullableString($input['expiry_date'] ?? null),
            $this->nullableInt($input['revalidation_grace_days'] ?? null),
            (string) $claims['sub'],
        );

        return ['status' => 201, 'body' => $result];
    }

    public function setStatus(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        $license = $this->licenses->setStatus(
            $params['id'],
            (string) ($input['status'] ?? ''),
            (string) $claims['sub'],
            $this->nullableString($input['notes'] ?? null),
        );

        return ['status' => 200, 'body' => ['license' => $license]];
    }

    public function updateDetails(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        $license = $this->licenses->updateDetails(
            $params['id'],
            (int) ($input['max_devices'] ?? 0),
            $this->nullableString($input['expiry_date'] ?? null),
            $this->nullableInt($input['revalidation_grace_days'] ?? null),
            (string) $claims['sub'],
        );

        return ['status' => 200, 'body' => ['license' => $license]];
    }

    public function listDevices(array $params, ?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['devices' => $this->licenses->listDevices($params['id'])]];
    }

    public function deactivateDevice(array $params, ?string $authorizationHeader): array
    {
        $claims = AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        $device = $this->licenses->deactivateDevice($params['id'], $params['deviceRowId'], (string) $claims['sub']);

        return ['status' => 200, 'body' => ['device' => $device]];
    }

    public function listActivationHistory(array $params, ?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['history' => $this->licenses->listActivationHistory($params['id'])]];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }
}
