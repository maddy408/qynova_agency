<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthException;
use App\Services\AuthService;

final class AuthController
{
    public function __construct(private readonly AuthService $auth)
    {
    }

    /** @return array{status: int, body: array<string,mixed>} */
    public function status(): array
    {
        return ['status' => 200, 'body' => ['needs_first_time_setup' => $this->auth->needsFirstTimeSetup()]];
    }

    /** @param array<string,mixed> $input */
    public function setup(array $input): array
    {
        $user = $this->auth->createFirstAdmin(
            (string) ($input['username'] ?? ''),
            (string) ($input['password'] ?? ''),
            (string) ($input['full_name'] ?? ''),
        );

        return ['status' => 201, 'body' => ['user' => $user]];
    }

    /** @param array<string,mixed> $input */
    public function login(array $input): array
    {
        $result = $this->auth->login(
            (string) ($input['username'] ?? ''),
            (string) ($input['password'] ?? ''),
        );

        return ['status' => 200, 'body' => $result];
    }

    public function me(?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        $profile = $this->auth->profile((string) $claims['sub']);

        if ($profile === null) {
            throw new AuthException('User no longer exists.', 401);
        }

        return ['status' => 200, 'body' => ['user' => $profile]];
    }

    public function logout(?string $authorizationHeader): array
    {
        // Tokens are stateless and short-lived (12h); logout is the client
        // discarding its copy. Still require a valid token so an
        // unauthenticated caller can't probe this endpoint.
        AuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['message' => 'Logged out.']];
    }

    /** @param array<string,mixed> $input */
    public function changeOwnPassword(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);

        $this->auth->changeOwnPassword(
            (string) $claims['sub'],
            (string) ($input['current_password'] ?? ''),
            (string) ($input['new_password'] ?? ''),
        );

        return ['status' => 200, 'body' => ['message' => 'Password changed.']];
    }

    public function listUsers(?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'users.manage');

        return ['status' => 200, 'body' => ['users' => $this->auth->listUsers()]];
    }

    /** @param array<string,mixed> $input */
    public function createUser(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'users.manage');

        $roleName = (string) ($input['role_name'] ?? '');
        $roleId = $this->auth->findRoleIdByName($roleName);
        if ($roleId === null) {
            throw new AuthException("Unknown role \"{$roleName}\".", 422);
        }

        $user = $this->auth->createUser(
            (string) ($input['username'] ?? ''),
            (string) ($input['password'] ?? ''),
            (string) ($input['full_name'] ?? ''),
            $roleId,
        );

        return ['status' => 201, 'body' => ['user' => $user]];
    }

    /** @param array<string,string> $params */
    public function setUserActive(array $params, bool $active, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'users.manage');

        $userId = $params['id'] ?? '';
        if ($userId === (string) $claims['sub'] && !$active) {
            throw new AuthException('You cannot deactivate your own account.', 422);
        }

        $this->auth->setUserActive($userId, $active);

        return ['status' => 200, 'body' => ['message' => $active ? 'User activated.' : 'User deactivated.']];
    }

    /** @param array<string,mixed> $input @param array<string,string> $params */
    public function adminResetPassword(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'users.manage');

        $this->auth->adminResetPassword($params['id'] ?? '', (string) ($input['new_password'] ?? ''));

        return ['status' => 200, 'body' => ['message' => 'Password reset.']];
    }
}
