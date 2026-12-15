<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class BuyerRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $buyer): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO buyers (id, land_id, buyer_name, contact, address, offer_amount, advance, balance, desired_cent_hundredths, desired_rate_per_cent, created_at, updated_at)
             VALUES (:id, :land_id, :buyer_name, :contact, :address, :offer_amount, :advance, :balance, :desired_cent_hundredths, :desired_rate_per_cent, :created_at, :updated_at)'
        );
        $stmt->execute([
            'desired_cent_hundredths' => null,
            'desired_rate_per_cent' => null,
        ] + $buyer);
    }

    public function assignToLand(string $id, string $landId, string $updatedAt): void
    {
        $this->pdo->prepare('UPDATE buyers SET land_id = :land_id, updated_at = :updated_at WHERE id = :id')
            ->execute(['land_id' => $landId, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return $this->pdo->query('SELECT * FROM buyers ORDER BY created_at DESC')->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM buyers WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function listByLand(string $landId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM buyers WHERE land_id = :id ORDER BY offer_amount DESC');
        $stmt->execute(['id' => $landId]);

        return $stmt->fetchAll();
    }
}
