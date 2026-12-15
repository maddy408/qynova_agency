<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\LandSaleService;

final class LandSaleController
{
    public function __construct(
        private readonly LandSaleService $sales,
        private readonly AuthService $auth,
    ) {
    }

    public function listAll(?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.view');

        return ['status' => 200, 'body' => ['land_sales' => $this->sales->listAll()]];
    }

    public function listForLand(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.view');

        return ['status' => 200, 'body' => ['land_sales' => $this->sales->listByLand($params['id'])]];
    }

    public function show(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.view');

        return ['status' => 200, 'body' => ['land_sale' => $this->sales->findByIdOrFail($params['id'])]];
    }

    /** @param array<string,mixed> $input */
    public function confirm(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.manage');

        $sale = $this->sales->confirmSale(
            $params['id'],
            $this->nullableString($input['seller_id'] ?? null),
            (string) ($input['buyer_id'] ?? ''),
            (string) ($input['sale_amount'] ?? '0'),
            (string) ($input['sale_date'] ?? gmdate('Y-m-d')),
            $this->nullableString($input['agreement_details'] ?? null),
            (string) $claims['sub'],
        );

        return ['status' => 201, 'body' => ['land_sale' => $sale]];
    }

    /** @param array<string,mixed> $input */
    public function recordPayment(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.manage');

        $sale = $this->sales->recordPayment(
            $params['id'],
            (string) ($input['payment_type'] ?? 'installment'),
            (string) ($input['amount'] ?? '0'),
            (string) ($input['payment_date'] ?? gmdate('Y-m-d')),
            (string) ($input['payment_method'] ?? 'cash'),
            $this->nullableString($input['bank_account_id'] ?? null),
            $this->nullableString($input['narration'] ?? null),
            (string) $claims['sub'],
        );

        return ['status' => 201, 'body' => ['land_sale' => $sale]];
    }

    public function listPayments(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'land.view');

        return ['status' => 200, 'body' => ['payments' => $this->sales->listPayments($params['id'])]];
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
