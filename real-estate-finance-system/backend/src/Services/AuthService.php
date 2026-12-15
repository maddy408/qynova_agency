<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\UserRepository;
use App\Support\Token;
use App\Support\Uuid;
use PDOException;

final class AuthService
{
    private const SESSION_TTL_SECONDS = 12 * 60 * 60; // 12 hours
    private const MIN_PASSWORD_LENGTH = 8;

    public function __construct(
        private readonly UserRepository $users,
        private readonly string $signingSecret,
    ) {
    }

    public function needsFirstTimeSetup(): bool
    {
        return $this->users->countUsers() === 0;
    }

    /**
     * First-time setup: the customer picks their own Admin username/password.
     * Deliberately refuses once any user exists - there is no universal
     * default password and this is not a "reset" endpoint.
     *
     * @return array<string,mixed> the created user (without password_hash)
     */
    public function createFirstAdmin(string $username, string $password, string $fullName): array
    {
        if (!$this->needsFirstTimeSetup()) {
            throw new AuthException('Setup has already been completed. Use the login screen.', 409);
        }

        $adminRole = $this->users->findRoleByName('admin');
        if ($adminRole === null) {
            // Should be unreachable - migration 0028 seeds this - but a
            // missing admin role would otherwise fail silently later.
            throw new AuthException('The admin role is missing. Run database migrations before setup.', 500);
        }

        return $this->createUser($username, $password, $fullName, $adminRole['id']);
    }

    /**
     * @return array<string,mixed> the created user (without password_hash)
     */
    public function createUser(string $username, string $password, string $fullName, string $roleId): array
    {
        $this->validateUsername($username);
        $this->validatePassword($password);

        if ($this->users->findRoleById($roleId) === null) {
            throw new AuthException('Selected role does not exist.', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $user = [
            'id' => Uuid::v4(),
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'full_name' => $fullName,
            'role_id' => $roleId,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        try {
            $this->users->insert($user);
        } catch (PDOException $e) {
            // Unique constraint on username - translate to a clean 409
            // rather than leaking the raw SQL error.
            throw new AuthException("Username \"{$username}\" is already taken.", 409, previous: $e);
        }

        unset($user['password_hash']);

        return $user;
    }

    /**
     * @return array{token: string, user: array<string,mixed>}
     */
    public function login(string $username, string $password): array
    {
        $user = $this->users->findByUsername($username);

        // Same generic failure for "no such user" and "wrong password" -
        // never reveal which one it was.
        if ($user === null || !password_verify($password, $user['password_hash'])) {
            throw new AuthException('Invalid username or password.', 401);
        }

        if (!(bool) $user['is_active']) {
            throw new AuthException('This account has been deactivated. Contact your administrator.', 403);
        }

        $role = $this->users->findRoleById($user['role_id']);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->users->updateLastLogin($user['id'], $now);

        $token = Token::issue([
            'sub' => $user['id'],
            'username' => $user['username'],
            'role' => $role['name'] ?? null,
        ], self::SESSION_TTL_SECONDS, $this->signingSecret);

        unset($user['password_hash']);
        $user['role_name'] = $role['name'] ?? null;

        return ['token' => $token, 'user' => $user];
    }

    /** @return array<string,mixed>|null the verified token claims, or null if invalid/expired */
    public function verifyToken(string $token): ?array
    {
        return Token::verify($token, $this->signingSecret);
    }

    public function changeOwnPassword(string $userId, string $currentPassword, string $newPassword): void
    {
        $user = $this->users->findById($userId);
        if ($user === null) {
            throw new AuthException('User not found.', 404);
        }

        if (!password_verify($currentPassword, $user['password_hash'])) {
            throw new AuthException('Current password is incorrect.', 401);
        }

        $this->validatePassword($newPassword);
        $this->users->updatePasswordHash($userId, password_hash($newPassword, PASSWORD_DEFAULT), gmdate('Y-m-d\TH:i:s\Z'));
    }

    /** Admin-initiated reset; does not require knowing the old password. */
    public function adminResetPassword(string $userId, string $newPassword): void
    {
        if ($this->users->findById($userId) === null) {
            throw new AuthException('User not found.', 404);
        }

        $this->validatePassword($newPassword);
        $this->users->updatePasswordHash($userId, password_hash($newPassword, PASSWORD_DEFAULT), gmdate('Y-m-d\TH:i:s\Z'));
    }

    public function setUserActive(string $userId, bool $active): void
    {
        if ($this->users->findById($userId) === null) {
            throw new AuthException('User not found.', 404);
        }

        $this->users->setActive($userId, $active, gmdate('Y-m-d\TH:i:s\Z'));
    }

    /** @return list<array<string,mixed>> */
    public function listUsers(): array
    {
        return $this->users->listAll();
    }

    /** @return array<string,mixed>|null the user profile (no password hash), or null if not found */
    public function profile(string $userId): ?array
    {
        $user = $this->users->findById($userId);
        if ($user === null) {
            return null;
        }

        $role = $this->users->findRoleById($user['role_id']);
        unset($user['password_hash']);
        $user['role_name'] = $role['name'] ?? null;

        return $user;
    }

    public function findRoleIdByName(string $roleName): ?string
    {
        return $this->users->findRoleByName($roleName)['id'] ?? null;
    }

    public function roleHasPermission(string $roleName, string $permissionCode): bool
    {
        $role = $this->users->findRoleByName($roleName);
        if ($role === null) {
            return false;
        }

        return in_array($permissionCode, $this->users->permissionCodesForRole($role['id']), true);
    }

    private function validateUsername(string $username): void
    {
        if (!preg_match('/^[a-zA-Z0-9_.]{3,100}$/', $username)) {
            throw new AuthException('Username must be 3-100 characters: letters, numbers, dot, or underscore only.', 422);
        }
    }

    private function validatePassword(string $password): void
    {
        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new AuthException('Password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.', 422);
        }
    }
}
