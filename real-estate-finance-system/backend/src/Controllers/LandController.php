<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\LandService;

final class LandController
{
    public function __construct(
        private readonly LandService $lands,
        private readonly AuthService $auth,
    ) {
    }

    public function search(array $query, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.view');

        return ['status' => 200, 'body' => ['lands' => $this->lands->search($query['q'] ?? null, $query['status'] ?? null)]];
    }

    public function show(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.view');

        return ['status' => 200, 'body' => ['land' => $this->lands->findByIdOrFail($params['id'])]];
    }

    /** @param array<string,mixed> $input */
    public function create(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.manage');

        $land = $this->lands->create(
            (string) ($input['land_name'] ?? ''),
            $this->nullableString($input['location'] ?? null),
            $this->nullableString($input['survey_number'] ?? null),
            $this->nullableString($input['patta_number'] ?? null),
            $this->nullableString($input['owner_name'] ?? null),
            $this->nullableString($input['owner_mobile'] ?? null),
            (string) ($input['total_cent'] ?? '0'),
            (string) ($input['rate_per_cent'] ?? '0'),
            $this->nullableString($input['notes'] ?? null),
        );

        return ['status' => 201, 'body' => ['land' => $land]];
    }

    /** @param array<string,mixed> $input */
    public function update(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.manage');

        $land = $this->lands->update(
            $params['id'],
            (string) ($input['land_name'] ?? ''),
            $this->nullableString($input['location'] ?? null),
            $this->nullableString($input['survey_number'] ?? null),
            $this->nullableString($input['patta_number'] ?? null),
            $this->nullableString($input['owner_name'] ?? null),
            $this->nullableString($input['owner_mobile'] ?? null),
            (string) ($input['total_cent'] ?? '0'),
            (string) ($input['rate_per_cent'] ?? '0'),
            $this->nullableString($input['notes'] ?? null),
        );

        return ['status' => 200, 'body' => ['land' => $land]];
    }

    /** @param array<string,mixed> $input */
    public function setStatus(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.manage');

        $land = $this->lands->setStatus($params['id'], (string) ($input['status'] ?? ''));

        return ['status' => 200, 'body' => ['land' => $land]];
    }

    public function delete(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'lands.manage');

        $this->lands->delete($params['id']);

        return ['status' => 200, 'body' => ['deleted' => true]];
    }

    public function listRateOffers(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.view');

        return ['status' => 200, 'body' => $this->lands->rateOfferSummary($params['id'])];
    }

    /** @param array<string,mixed> $input */
    public function addRateOffer(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.manage');

        $summary = $this->lands->addRateOffer(
            $params['id'],
            (string) ($input['person_name'] ?? ''),
            $this->nullableString($input['mobile'] ?? null),
            (string) ($input['cent'] ?? '0'),
            (string) ($input['rate_per_cent'] ?? '0'),
            $this->nullableString($input['profit_interest'] ?? null),
            $this->nullableString($input['remarks'] ?? null),
        );

        return ['status' => 201, 'body' => $summary];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
