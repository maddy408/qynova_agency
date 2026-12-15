<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\BuyerService;

final class BuyerController
{
    public function __construct(
        private readonly BuyerService $buyers,
        private readonly AuthService $auth,
    ) {
    }

    public function listAll(?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'buyers_sellers.view');

        return ['status' => 200, 'body' => ['buyers' => $this->buyers->listAll()]];
    }

    /** @param array<string,mixed> $input */
    public function createIndependent(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'buyers_sellers.manage');

        $buyer = $this->buyers->createIndependent(
            (string) ($input['buyer_name'] ?? ''),
            $this->nullableString($input['contact'] ?? null),
            $this->nullableString($input['address'] ?? null),
            (string) ($input['desired_cent'] ?? '0'),
            (string) ($input['desired_rate_per_cent'] ?? '0'),
            (string) ($input['advance'] ?? '0'),
        );

        return ['status' => 201, 'body' => ['buyer' => $buyer]];
    }

    public function listForLand(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'buyers_sellers.view');

        return ['status' => 200, 'body' => ['buyers' => $this->buyers->listByLand($params['id'])]];
    }

    /** @param array<string,mixed> $input */
    public function create(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'buyers_sellers.manage');

        $buyer = $this->buyers->create(
            $params['id'],
            (string) ($input['buyer_name'] ?? ''),
            $this->nullableString($input['contact'] ?? null),
            $this->nullableString($input['address'] ?? null),
            (string) ($input['offer_amount'] ?? '0'),
            (string) ($input['advance'] ?? '0'),
        );

        return ['status' => 201, 'body' => ['buyer' => $buyer]];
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
