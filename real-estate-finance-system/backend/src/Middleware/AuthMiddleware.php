<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\AuthException;
use App\Services\AuthService;

final class AuthMiddleware
{
    /** @return array<string,mixed> the verified token claims */
    public static function authenticate(AuthService $auth, ?string $authorizationHeader): array
    {
        if ($authorizationHeader === null || !str_starts_with($authorizationHeader, 'Bearer ')) {
            throw new AuthException('Missing or malformed Authorization header.', 401);
        }

        $token = substr($authorizationHeader, strlen('Bearer '));
        $claims = $auth->verifyToken($token);

        if ($claims === null) {
            throw new AuthException('Session is invalid or has expired. Please log in again.', 401);
        }

        return $claims;
    }
}
