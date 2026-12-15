<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\CashService;

final class CashController
{
    public function __construct(
        private readonly CashService $cash,
        private readonly AuthService $auth,
    ) {
    }

    public function status(?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'cash.view');

        return ['status' => 200, 'body' => ['balance' => $this->cash->balance(), 'transactions' => $this->cash->recent()]];
    }

    /** @param array<string,mixed> $input */
    public function receipt(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'cash.manage');

        $this->cash->receipt((string) ($input['amount'] ?? '0'), $this->nullableString($input['narration'] ?? null), (string) $claims['sub']);

        return ['status' => 200, 'body' => ['balance' => $this->cash->balance()]];
    }

    /** @param array<string,mixed> $input */
    public function payment(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'cash.manage');

        $this->cash->payment((string) ($input['amount'] ?? '0'), $this->nullableString($input['narration'] ?? null), (string) $claims['sub']);

        return ['status' => 200, 'body' => ['balance' => $this->cash->balance()]];
    }

    public function delete(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'cash.manage');

        $this->cash->deleteTransaction($params['id']);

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
