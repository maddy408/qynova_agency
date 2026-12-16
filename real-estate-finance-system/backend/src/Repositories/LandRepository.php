<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class LandRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $land): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO lands (id, land_name, location, survey_number, patta_number, owner_name, owner_mobile,
                total_cent_hundredths, rate_per_cent, total_land_value, notes, status, created_at, updated_at)
             VALUES (:id, :land_name, :location, :survey_number, :patta_number, :owner_name, :owner_mobile,
                :total_cent_hundredths, :rate_per_cent, :total_land_value, :notes, :status, :created_at, :updated_at)'
        );
        $stmt->execute($land);
    }

    public function update(string $id, array $fields, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE lands SET land_name = :land_name, location = :location, survey_number = :survey_number,
                patta_number = :patta_number, owner_name = :owner_name, owner_mobile = :owner_mobile,
                total_cent_hundredths = :total_cent_hundredths, rate_per_cent = :rate_per_cent,
                total_land_value = :total_land_value, notes = :notes, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute($fields + ['id' => $id, 'updated_at' => $updatedAt]);
    }

    public function setStatus(string $id, string $status, string $updatedAt): void
    {
        $this->pdo->prepare('UPDATE lands SET status = :status, updated_at = :updated_at WHERE id = :id')
            ->execute(['status' => $status, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function softDelete(string $id, string $deletedAt): void
    {
        $this->pdo->prepare('UPDATE lands SET deleted_at = :deleted_at, updated_at = :deleted_at WHERE id = :id')
            ->execute(['deleted_at' => $deletedAt, 'id' => $id]);
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM lands WHERE id = :id AND deleted_at IS NULL');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query, ?string $status): array
    {
        $sql = '
            SELECT l.*,
                   (SELECT COUNT(*) FROM buyers b WHERE b.land_id = l.id) AS buyer_count,
                   (SELECT b.id FROM buyers b WHERE b.land_id = l.id ORDER BY b.offer_amount DESC LIMIT 1) AS best_buyer_id,
                   (SELECT b.buyer_name FROM buyers b WHERE b.land_id = l.id ORDER BY b.offer_amount DESC LIMIT 1) AS best_buyer_name,
                   (SELECT b.contact FROM buyers b WHERE b.land_id = l.id ORDER BY b.offer_amount DESC LIMIT 1) AS best_buyer_contact,
                   (SELECT b.offer_amount FROM buyers b WHERE b.land_id = l.id ORDER BY b.offer_amount DESC LIMIT 1) AS best_buyer_offer,
                   (SELECT s.id FROM sellers s WHERE s.land_id = l.id ORDER BY s.created_at DESC LIMIT 1) AS seller_id,
                   (SELECT s.seller_name FROM sellers s WHERE s.land_id = l.id ORDER BY s.created_at DESC LIMIT 1) AS seller_name,
                   (SELECT s.expected_amount FROM sellers s WHERE s.land_id = l.id ORDER BY s.created_at DESC LIMIT 1) AS seller_expected_amount
            FROM lands l
            WHERE l.deleted_at IS NULL
        ';
        $params = [];

        if ($query !== null && $query !== '') {
            $sql .= ' AND (l.land_name LIKE :q1 OR l.survey_number LIKE :q2 OR l.patta_number LIKE :q3 OR l.owner_name LIKE :q4)';
            $like = '%' . $query . '%';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
            $params['q4'] = $like;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND l.status = :status';
            $params['status'] = $status;
        }
        $sql .= ' ORDER BY l.created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }
}
