<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\SellerService;

final class SellerController
{
    public function __construct(
        private readonly SellerService $sellers,
        private readonly AuthService $auth,
    ) {
    }

    public function listForLand(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'buyers_sellers.view');

        return ['status' => 200, 'body' => ['sellers' => $this->sellers->listByLand($params['id'])]];
    }

    /** @param array<string,mixed> $input */
    public function create(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'buyers_sellers.manage');

        $seller = $this->sellers->create(
            $params['id'],
            (string) ($input['seller_name'] ?? ''),
            $this->nullableString($input['contact'] ?? null),
            $this->nullableString($input['address'] ?? null),
            (string) ($input['expected_amount'] ?? '0'),
            (string) ($input['purchase_rate'] ?? '0'),
        );

        return ['status' => 201, 'body' => ['seller' => $seller]];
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
