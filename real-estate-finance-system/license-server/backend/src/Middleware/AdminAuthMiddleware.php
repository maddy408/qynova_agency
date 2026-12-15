<?php

declare(strict_types=1);

namespace LicenseServer\Middleware;

use LicenseServer\Services\AdminAuthService;
use LicenseServer\Services\LicenseServerException;

final class AdminAuthMiddleware
{
    /** @return array<string,mixed> the verified token claims */
    public static function authenticate(AdminAuthService $auth, ?string $authorizationHeader): array
    {
        if ($authorizationHeader === null || !str_starts_with($authorizationHeader, 'Bearer ')) {
            throw new LicenseServerException('Missing or malformed Authorization header.', 401);
        }

        $token = substr($authorizationHeader, strlen('Bearer '));
        $claims = $auth->verifyToken($token);

        if ($claims === null) {
            throw new LicenseServerException('Session is invalid or has expired. Please log in again.', 401);
        }

        return $claims;
    }
}
