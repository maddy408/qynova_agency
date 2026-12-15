<?php

declare(strict_types=1);

namespace LicenseServer\Repositories;

use LicenseServer\Database\MySQLConnection;
use PDO;

final class ProductRepository
{
    private PDO $pdo;

    public function __construct(MySQLConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return $this->pdo->query('SELECT * FROM license_products ORDER BY name ASC')->fetchAll();
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_products WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }
}
