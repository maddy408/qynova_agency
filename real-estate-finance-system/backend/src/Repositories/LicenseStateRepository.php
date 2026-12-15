<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class LicenseStateRepository
{
    private const SINGLETON_ID = 'current';

    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    /** @return array<string,mixed>|null */
    public function get(): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_state WHERE id = :id');
        $stmt->execute(['id' => self::SINGLETON_ID]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $fields */
    public function upsert(array $fields): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $existing = $this->get();

        $fields['id'] = self::SINGLETON_ID;
        $fields['updated_at'] = $now;

        if ($existing === null) {
            $fields['created_at'] = $now;
            $columns = array_keys($fields);
            $placeholders = array_map(static fn (string $c) => ":{$c}", $columns);
            $sql = 'INSERT INTO license_state (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')';
            $this->pdo->prepare($sql)->execute($fields);

            return;
        }

        unset($fields['id']);
        $assignments = implode(', ', array_map(static fn (string $c) => "{$c} = :{$c}", array_keys($fields)));
        $fields['id'] = self::SINGLETON_ID;
        $this->pdo->prepare("UPDATE license_state SET {$assignments} WHERE id = :id")->execute($fields);
    }
}
