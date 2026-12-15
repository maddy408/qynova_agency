<?php

declare(strict_types=1);

namespace LicenseServer\Database;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Simpler than the customer app's runner (no SQLite/MySQL dual-dialect
 * concern - this server is always MySQL). Migration files return:
 *
 *   return [
 *       'description' => '...',
 *       'up' => function (PDO $pdo): void { ... },
 *   ];
 *
 * MySQL DDL implicitly commits, so each migration should be idempotent
 * (IF NOT EXISTS) rather than relying on transactional rollback.
 */
final class MigrationRunner
{
    public function __construct(
        private readonly MySQLConnection $connection,
        private readonly string $migrationsPath,
    ) {
    }

    public function ensureMigrationsTable(): void
    {
        $this->connection->pdo()->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(191) PRIMARY KEY,
                description VARCHAR(255) NOT NULL,
                applied_at DATETIME NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    /** @return string[] */
    public function appliedVersions(): array
    {
        $this->ensureMigrationsTable();

        return $this->connection->pdo()->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return string[] versions applied during this call */
    public function run(): array
    {
        $this->ensureMigrationsTable();
        $applied = $this->appliedVersions();

        $files = glob(rtrim($this->migrationsPath, '/\\') . '/*.php') ?: [];
        sort($files);

        $pdo = $this->connection->pdo();
        $ranNow = [];

        foreach ($files as $file) {
            $version = basename($file, '.php');
            if (in_array($version, $applied, true)) {
                continue;
            }

            $migration = require $file;
            if (!is_array($migration) || !isset($migration['up']) || !is_callable($migration['up'])) {
                throw new RuntimeException("Migration file does not return a valid definition: {$file}");
            }

            try {
                ($migration['up'])($pdo);

                $stmt = $pdo->prepare(
                    'INSERT INTO schema_migrations (version, description, applied_at) VALUES (:version, :description, :applied_at)'
                );
                $stmt->execute([
                    'version' => $version,
                    'description' => $migration['description'] ?? $version,
                    'applied_at' => gmdate('Y-m-d H:i:s'),
                ]);

                $ranNow[] = $version;
            } catch (Throwable $e) {
                throw new RuntimeException("Migration \"{$version}\" failed: " . $e->getMessage(), 0, $e);
            }
        }

        return $ranNow;
    }
}
