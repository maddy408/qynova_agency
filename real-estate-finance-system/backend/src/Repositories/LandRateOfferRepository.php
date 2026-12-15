<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class LandRateOfferRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $offer): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO land_rate_offers (id, land_id, person_name, mobile, cent_hundredths, rate_per_cent, total_value, profit_interest, remarks, created_at, updated_at)
             VALUES (:id, :land_id, :person_name, :mobile, :cent_hundredths, :rate_per_cent, :total_value, :profit_interest, :remarks, :created_at, :updated_at)'
        );
        $stmt->execute($offer);
    }

    /** @return list<array<string,mixed>> */
    public function listByLand(string $landId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM land_rate_offers WHERE land_id = :id ORDER BY rate_per_cent DESC');
        $stmt->execute(['id' => $landId]);

        return $stmt->fetchAll();
    }
}
