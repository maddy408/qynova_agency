<?php

declare(strict_types=1);

namespace LicenseServer\Services;

use LicenseServer\Repositories\LicenseAdminRepository;
use LicenseServer\Support\Token;
use LicenseServer\Support\Uuid;
use PDOException;

final class AdminAuthService
{
    private const SESSION_TTL_SECONDS = 12 * 60 * 60;
    private const MIN_PASSWORD_LENGTH = 8;

    public function __construct(
        private readonly LicenseAdminRepository $admins,
        private readonly string $signingSecret,
    ) {
    }

    public function needsFirstTimeSetup(): bool
    {
        return $this->admins->countAdmins() === 0;
    }

    /** @return array<string,mixed> the created admin (without password_hash) */
    public function createFirstAdmin(string $username, string $password, string $fullName): array
    {
        if (!$this->needsFirstTimeSetup()) {
            throw new LicenseServerException('Setup has already been completed. Use the login screen.', 409);
        }

        return $this->createAdmin($username, $password, $fullName);
    }

    /** @return array<string,mixed> the created admin (without password_hash) */
    public function createAdmin(string $username, string $password, string $fullName): array
    {
        $this->validateUsername($username);
        $this->validatePassword($password);

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $admin = [
            'id' => Uuid::v4(),
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'full_name' => $fullName,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        try {
            $this->admins->insert($admin);
        } catch (PDOException $e) {
            throw new LicenseServerException("Username \"{$username}\" is already taken.", 409, previous: $e);
        }

        unset($admin['password_hash']);

        return $admin;
    }

    /** @return array{token: string, admin: array<string,mixed>} */
    public function login(string $username, string $password): array
    {
        $admin = $this->admins->findByUsername($username);

        if ($admin === null || !password_verify($password, $admin['password_hash'])) {
            throw new LicenseServerException('Invalid username or password.', 401);
        }

        if (!(bool) $admin['is_active']) {
            throw new LicenseServerException('This admin account has been deactivated.', 403);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->admins->updateLastLogin($admin['id'], $now);

        $token = Token::issue(['sub' => $admin['id'], 'username' => $admin['username']], self::SESSION_TTL_SECONDS, $this->signingSecret);

        unset($admin['password_hash']);

        return ['token' => $token, 'admin' => $admin];
    }

    public function verifyToken(string $token): ?array
    {
        return Token::verify($token, $this->signingSecret);
    }

    public function profile(string $adminId): ?array
    {
        $admin = $this->admins->findById($adminId);
        if ($admin === null) {
            return null;
        }

        unset($admin['password_hash']);

        return $admin;
    }

    private function validateUsername(string $username): void
    {
        if (!preg_match('/^[a-zA-Z0-9_.]{3,100}$/', $username)) {
            throw new LicenseServerException('Username must be 3-100 characters: letters, numbers, dot, or underscore only.', 422);
        }
    }

    private function validatePassword(string $password): void
    {
        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new LicenseServerException('Password must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.', 422);
        }
    }
}
