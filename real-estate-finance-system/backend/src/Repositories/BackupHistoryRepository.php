<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use App\Services\BusinessException;
use PDO;

final class BackupHistoryRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    /** @param array<string,mixed> $data */
    public function insert(array $data): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO backup_history (id, backup_name, backup_type, date_from, date_to, file_path, file_size, status, created_by, file_hash, created_at)
             VALUES (:id, :backup_name, :backup_type, :date_from, :date_to, :file_path, :file_size, :status, :created_by, :file_hash, :created_at)'
        );
        $stmt->execute($data + ['file_hash' => null, 'created_at' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    /**
     * Finds a previously-recorded backup with the exact same file content
     * (by sha256), restricted to a given backup_type - used to detect "this
     * exact ZIP was already imported before" without relying on filename or
     * upload time, which tell you nothing about the actual bytes.
     *
     * @return array<string,mixed>|null
     */
    public function findByHash(string $hash, string $backupType): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM backup_history WHERE file_hash = :hash AND backup_type = :backup_type ORDER BY created_at DESC LIMIT 1'
        );
        $stmt->execute(['hash' => $hash, 'backup_type' => $backupType]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string,mixed> */
    public function findOrFail(string $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM backup_history WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw new BusinessException('Backup not found.', 404);
        }

        return $row;
    }

    /** @return list<array<string,mixed>> */
    public function listRecent(int $limit = 200): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM backup_history ORDER BY created_at DESC LIMIT :limit');
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }
}
