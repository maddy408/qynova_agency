<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class IncomeEntryRepository
{
    private PDO $pdo;

    private const LIST_SELECT = "
        SELECT e.*, c.name AS category_name
        FROM income_entries e
        JOIN income_categories c ON c.id = e.category_id
    ";

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $entry): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO income_entries (id, category_id, entry_date, amount, payment_method, bank_account_id, bill_number, receipt_number, narration, created_by, created_at, updated_at)
             VALUES (:id, :category_id, :entry_date, :amount, :payment_method, :bank_account_id, :bill_number, :receipt_number, :narration, :created_by, :created_at, :updated_at)'
        );
        $stmt->execute($entry);
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(self::LIST_SELECT . ' WHERE e.id = :id AND e.deleted_at IS NULL');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $dateFrom, ?string $dateTo, ?string $categoryId): array
    {
        $sql = self::LIST_SELECT . ' WHERE e.deleted_at IS NULL';
        $params = [];

        if ($dateFrom !== null) {
            $sql .= ' AND e.entry_date >= :from';
            $params['from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $sql .= ' AND e.entry_date <= :to';
            $params['to'] = $dateTo;
        }
        if ($categoryId !== null) {
            $sql .= ' AND e.category_id = :category_id';
            $params['category_id'] = $categoryId;
        }
        $sql .= ' ORDER BY e.entry_date DESC, e.created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    public function softDelete(string $id, string $deletedAt): void
    {
        $this->pdo->prepare('UPDATE income_entries SET deleted_at = :deleted_at, updated_at = :deleted_at WHERE id = :id')
            ->execute(['deleted_at' => $deletedAt, 'id' => $id]);
    }
}
