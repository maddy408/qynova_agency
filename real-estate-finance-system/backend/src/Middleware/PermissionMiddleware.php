<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\AuthException;
use App\Services\AuthService;

final class PermissionMiddleware
{
    /** @param array<string,mixed> $claims from AuthMiddleware::authenticate() */
    public static function require(AuthService $auth, array $claims, string $permissionCode): void
    {
        $role = $claims['role'] ?? null;

        if (!is_string($role) || !$auth->roleHasPermission($role, $permissionCode)) {
            throw new AuthException("You don't have permission to do that (requires \"{$permissionCode}\").", 403);
        }
    }
}
