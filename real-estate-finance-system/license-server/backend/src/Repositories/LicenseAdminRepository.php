<?php

declare(strict_types=1);

namespace LicenseServer\Repositories;

use LicenseServer\Database\MySQLConnection;
use PDO;

final class LicenseAdminRepository
{
    private PDO $pdo;

    public function __construct(MySQLConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function countAdmins(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM license_admins')->fetchColumn();
    }

    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_admins WHERE username = :username');
        $stmt->execute(['username' => $username]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_admins WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function insert(array $admin): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO license_admins (id, username, password_hash, full_name, is_active, created_at, updated_at)
             VALUES (:id, :username, :password_hash, :full_name, :is_active, :created_at, :updated_at)'
        );
        $stmt->execute([
            'id' => $admin['id'],
            'username' => $admin['username'],
            'password_hash' => $admin['password_hash'],
            'full_name' => $admin['full_name'],
            'is_active' => $admin['is_active'] ? 1 : 0,
            'created_at' => $admin['created_at'],
            'updated_at' => $admin['updated_at'],
        ]);
    }

    public function updateLastLogin(string $id, string $timestamp): void
    {
        $this->pdo->prepare('UPDATE license_admins SET last_login_at = :t WHERE id = :id')
            ->execute(['t' => $timestamp, 'id' => $id]);
    }
}
