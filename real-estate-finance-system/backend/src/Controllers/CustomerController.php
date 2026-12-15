<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\CustomerService;

final class CustomerController
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly AuthService $auth,
    ) {
    }

    public function search(array $query, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'customers.view');

        return ['status' => 200, 'body' => ['customers' => $this->customers->search($query['q'] ?? null)]];
    }

    public function show(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'customers.view');

        return ['status' => 200, 'body' => ['customer' => $this->customers->findByIdOrFail($params['id'])]];
    }

    /** @param array<string,mixed> $input */
    public function create(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'customers.manage');

        $customer = $this->customers->create(
            (string) ($input['name'] ?? ''),
            $this->nullableString($input['mobile'] ?? null),
            $this->nullableString($input['alternate_mobile'] ?? null),
            $this->nullableString($input['address'] ?? null),
            $this->nullableString($input['city'] ?? null),
            $this->nullableString($input['notes'] ?? null),
        );

        return ['status' => 201, 'body' => ['customer' => $customer]];
    }

    /** @param array<string,mixed> $input */
    public function update(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'customers.manage');

        $customer = $this->customers->update(
            $params['id'],
            (string) ($input['name'] ?? ''),
            $this->nullableString($input['mobile'] ?? null),
            $this->nullableString($input['alternate_mobile'] ?? null),
            $this->nullableString($input['address'] ?? null),
            $this->nullableString($input['city'] ?? null),
            $this->nullableString($input['notes'] ?? null),
        );

        return ['status' => 200, 'body' => ['customer' => $customer]];
    }

    /** @param array<string,mixed> $input */
    public function setStatus(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'customers.manage');

        $customer = $this->customers->setStatus($params['id'], (string) ($input['status'] ?? ''));

        return ['status' => 200, 'body' => ['customer' => $customer]];
    }

    public function delete(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'customers.manage');

        $this->customers->delete($params['id']);

        return ['status' => 200, 'body' => ['deleted' => true]];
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
