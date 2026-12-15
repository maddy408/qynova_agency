<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class UserRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function countUsers(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = :username');
        $stmt->execute(['username' => $username]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    public function findRoleByName(string $name): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM roles WHERE name = :name');
        $stmt->execute(['name' => $name]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    public function findRoleById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM roles WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function insert(array $user): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, full_name, role_id, is_active, created_at, updated_at)
             VALUES (:id, :username, :password_hash, :full_name, :role_id, :is_active, :created_at, :updated_at)'
        );
        $stmt->execute([
            'id' => $user['id'],
            'username' => $user['username'],
            'password_hash' => $user['password_hash'],
            'full_name' => $user['full_name'],
            'role_id' => $user['role_id'],
            'is_active' => $user['is_active'] ? 1 : 0,
            'created_at' => $user['created_at'],
            'updated_at' => $user['updated_at'],
        ]);
    }

    public function updatePasswordHash(string $id, string $passwordHash, string $updatedAt): void
    {
        $this->pdo->prepare('UPDATE users SET password_hash = :hash, updated_at = :updated_at WHERE id = :id')
            ->execute(['hash' => $passwordHash, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function updateLastLogin(string $id, string $timestamp): void
    {
        $this->pdo->prepare('UPDATE users SET last_login_at = :t WHERE id = :id')
            ->execute(['t' => $timestamp, 'id' => $id]);
    }

    public function setActive(string $id, bool $active, string $updatedAt): void
    {
        $this->pdo->prepare('UPDATE users SET is_active = :active, updated_at = :updated_at WHERE id = :id')
            ->execute(['active' => $active ? 1 : 0, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        $stmt = $this->pdo->query(
            'SELECT u.id, u.username, u.full_name, u.is_active, u.last_login_at, u.created_at, r.name AS role_name
             FROM users u JOIN roles r ON r.id = u.role_id
             ORDER BY u.created_at ASC'
        );

        return $stmt->fetchAll();
    }

    /** @return string[] permission codes granted to this role */
    public function permissionCodesForRole(string $roleId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.code FROM role_permissions rp
             JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = :role_id'
        );
        $stmt->execute(['role_id' => $roleId]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
