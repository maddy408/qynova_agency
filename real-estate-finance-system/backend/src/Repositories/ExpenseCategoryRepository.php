<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class ExpenseCategoryRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $category): void
    {
        $this->pdo->prepare('INSERT INTO expense_categories (id, name, created_at, updated_at) VALUES (:id, :name, :created_at, :updated_at)')
            ->execute($category);
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM expense_categories WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return $this->pdo->query('SELECT * FROM expense_categories ORDER BY name ASC')->fetchAll();
    }
}
