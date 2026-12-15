<?php

declare(strict_types=1);

namespace LicenseServer\Controllers;

use LicenseServer\Middleware\AdminAuthMiddleware;
use LicenseServer\Services\AdminAuthService;
use LicenseServer\Services\CustomerService;

final class CustomerController
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly AdminAuthService $auth,
    ) {
    }

    public function search(array $query, ?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['customers' => $this->customers->search($query['q'] ?? null)]];
    }

    public function show(array $params, ?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['customer' => $this->customers->findById($params['id'])]];
    }

    public function create(array $input, ?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        $customer = $this->customers->create(
            (string) ($input['name'] ?? ''),
            $this->nullableString($input['email'] ?? null),
            $this->nullableString($input['phone'] ?? null),
            $this->nullableString($input['address'] ?? null),
            $this->nullableString($input['notes'] ?? null),
        );

        return ['status' => 201, 'body' => ['customer' => $customer]];
    }

    public function update(array $input, array $params, ?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        $customer = $this->customers->update(
            $params['id'],
            (string) ($input['name'] ?? ''),
            $this->nullableString($input['email'] ?? null),
            $this->nullableString($input['phone'] ?? null),
            $this->nullableString($input['address'] ?? null),
            $this->nullableString($input['notes'] ?? null),
        );

        return ['status' => 200, 'body' => ['customer' => $customer]];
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
