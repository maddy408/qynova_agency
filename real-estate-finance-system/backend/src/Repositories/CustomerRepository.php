<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class CustomerRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $customer): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO customers (id, customer_code, name, mobile, alternate_mobile, address, city, notes, status, created_at, updated_at)
             VALUES (:id, :customer_code, :name, :mobile, :alternate_mobile, :address, :city, :notes, :status, :created_at, :updated_at)'
        );
        $stmt->execute($customer);
    }

    public function update(string $id, array $fields, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE customers SET name = :name, mobile = :mobile, alternate_mobile = :alternate_mobile,
                address = :address, city = :city, notes = :notes, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            'id' => $id,
            'name' => $fields['name'],
            'mobile' => $fields['mobile'],
            'alternate_mobile' => $fields['alternate_mobile'],
            'address' => $fields['address'],
            'city' => $fields['city'],
            'notes' => $fields['notes'],
            'updated_at' => $updatedAt,
        ]);
    }

    public function setStatus(string $id, string $status, string $updatedAt): void
    {
        $this->pdo->prepare('UPDATE customers SET status = :status, updated_at = :updated_at WHERE id = :id')
            ->execute(['status' => $status, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function softDelete(string $id, string $deletedAt): void
    {
        $this->pdo->prepare('UPDATE customers SET deleted_at = :deleted_at, updated_at = :deleted_at WHERE id = :id')
            ->execute(['deleted_at' => $deletedAt, 'id' => $id]);
    }

    public function hasLoans(string $customerId): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM finance_documents WHERE customer_id = :id AND deleted_at IS NULL');
        $stmt->execute(['id' => $customerId]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM customers WHERE id = :id AND deleted_at IS NULL');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    public function findByMobile(string $mobile, ?string $excludeId = null): ?array
    {
        if ($excludeId !== null) {
            $stmt = $this->pdo->prepare('SELECT * FROM customers WHERE mobile = :mobile AND id != :id AND deleted_at IS NULL LIMIT 1');
            $stmt->execute(['mobile' => $mobile, 'id' => $excludeId]);
        } else {
            $stmt = $this->pdo->prepare('SELECT * FROM customers WHERE mobile = :mobile AND deleted_at IS NULL LIMIT 1');
            $stmt->execute(['mobile' => $mobile]);
        }
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query): array
    {
        if ($query === null || $query === '') {
            return $this->pdo->query('SELECT * FROM customers WHERE deleted_at IS NULL ORDER BY created_at DESC')->fetchAll();
        }

        $stmt = $this->pdo->prepare(
            'SELECT * FROM customers WHERE deleted_at IS NULL AND (name LIKE :q1 OR mobile LIKE :q2 OR customer_code LIKE :q3) ORDER BY created_at DESC'
        );
        $like = '%' . $query . '%';
        $stmt->execute(['q1' => $like, 'q2' => $like, 'q3' => $like]);

        return $stmt->fetchAll();
    }

    public function nextCustomerCode(): string
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM customers')->fetchColumn();

        return 'CUST-' . str_pad((string) ($count + 1), 5, '0', STR_PAD_LEFT);
    }
}
