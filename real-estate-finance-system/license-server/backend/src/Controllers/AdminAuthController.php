<?php

declare(strict_types=1);

namespace LicenseServer\Controllers;

use LicenseServer\Middleware\AdminAuthMiddleware;
use LicenseServer\Services\AdminAuthService;
use LicenseServer\Services\LicenseServerException;

final class AdminAuthController
{
    public function __construct(private readonly AdminAuthService $auth)
    {
    }

    public function status(): array
    {
        return ['status' => 200, 'body' => ['needs_first_time_setup' => $this->auth->needsFirstTimeSetup()]];
    }

    public function setup(array $input): array
    {
        $admin = $this->auth->createFirstAdmin(
            (string) ($input['username'] ?? ''),
            (string) ($input['password'] ?? ''),
            (string) ($input['full_name'] ?? ''),
        );

        return ['status' => 201, 'body' => ['admin' => $admin]];
    }

    public function login(array $input): array
    {
        $result = $this->auth->login((string) ($input['username'] ?? ''), (string) ($input['password'] ?? ''));

        return ['status' => 200, 'body' => $result];
    }

    public function me(?string $authorizationHeader): array
    {
        $claims = AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);
        $profile = $this->auth->profile((string) $claims['sub']);

        if ($profile === null) {
            throw new LicenseServerException('Admin no longer exists.', 401);
        }

        return ['status' => 200, 'body' => ['admin' => $profile]];
    }

    public function logout(?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['message' => 'Logged out.']];
    }
}
