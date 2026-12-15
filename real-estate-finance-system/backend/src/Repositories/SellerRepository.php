<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class SellerRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $seller): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sellers (id, land_id, seller_name, contact, address, expected_amount, purchase_rate, created_at, updated_at)
             VALUES (:id, :land_id, :seller_name, :contact, :address, :expected_amount, :purchase_rate, :created_at, :updated_at)'
        );
        $stmt->execute($seller);
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sellers WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function listByLand(string $landId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sellers WHERE land_id = :id ORDER BY created_at DESC');
        $stmt->execute(['id' => $landId]);

        return $stmt->fetchAll();
    }
}
