<?php

declare(strict_types=1);

namespace LicenseServer\Repositories;

use LicenseServer\Database\MySQLConnection;
use PDO;

final class CustomerRepository
{
    private PDO $pdo;

    public function __construct(MySQLConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $customer): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO license_customers (id, name, email, phone, address, notes, created_at, updated_at)
             VALUES (:id, :name, :email, :phone, :address, :notes, :created_at, :updated_at)'
        );
        $stmt->execute($customer);
    }

    public function update(string $id, array $fields, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE license_customers SET name = :name, email = :email, phone = :phone, address = :address, notes = :notes, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $id,
            'name' => $fields['name'],
            'email' => $fields['email'],
            'phone' => $fields['phone'],
            'address' => $fields['address'],
            'notes' => $fields['notes'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_customers WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query): array
    {
        if ($query === null || $query === '') {
            $stmt = $this->pdo->query('SELECT * FROM license_customers ORDER BY created_at DESC');

            return $stmt->fetchAll();
        }

        // Native (non-emulated) MySQL prepares don't allow the same named
        // placeholder to repeat, so each LIKE gets its own even though the
        // bound value is identical.
        $stmt = $this->pdo->prepare(
            'SELECT * FROM license_customers WHERE name LIKE :q1 OR email LIKE :q2 OR phone LIKE :q3 ORDER BY created_at DESC'
        );
        $like = '%' . $query . '%';
        $stmt->execute(['q1' => $like, 'q2' => $like, 'q3' => $like]);

        return $stmt->fetchAll();
    }
}
