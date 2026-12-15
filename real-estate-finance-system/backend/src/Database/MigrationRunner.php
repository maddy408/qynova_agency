<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Runs versioned migrations against either driver. Each migration file in
 * migrations/ returns an array:
 *
 *   return [
 *       'description' => 'Create system_settings table',
 *       'up' => function (PDO $pdo, string $driver): void { ... },
 *   ];
 *
 * The filename (without .php) is the version identifier, so migrations must
 * sort in the order they should run (e.g. 0001_, 0002_, ...).
 *
 * Note: MySQL DDL statements (CREATE/ALTER TABLE) cause an implicit commit
 * and cannot be rolled back; SQLite DDL is transactional. A failed migration
 * on MySQL may leave partial DDL applied — this is a MySQL limitation, not a
 * bug in this runner. Keep each migration file focused on one logical change
 * so partial failures are easy to diagnose and re-run idempotently (use
 * "IF NOT EXISTS" / "IF EXISTS" guards).
 */
final class MigrationRunner
{
    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly string $migrationsPath,
    ) {
    }

    public function ensureMigrationsTable(): void
    {
        $pdo = $this->connection->pdo();

        $sql = $this->connection->driver() === 'sqlite'
            ? 'CREATE TABLE IF NOT EXISTS schema_migrations (
                version TEXT PRIMARY KEY,
                description TEXT NOT NULL,
                applied_at TEXT NOT NULL
              )'
            : 'CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(191) PRIMARY KEY,
                description VARCHAR(255) NOT NULL,
                applied_at DATETIME NOT NULL
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        $pdo->exec($sql);
    }

    /** @return string[] */
    public function appliedVersions(): array
    {
        $this->ensureMigrationsTable();

        $stmt = $this->connection->pdo()->query('SELECT version FROM schema_migrations');

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Runs every pending migration in filename order.
     *
     * @return string[] versions applied during this call
     */
    public function run(): array
    {
        $this->ensureMigrationsTable();
        $applied = $this->appliedVersions();

        $files = glob(rtrim($this->migrationsPath, '/\\') . '/*.php') ?: [];
        sort($files);

        $pdo = $this->connection->pdo();
        $driver = $this->connection->driver();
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

            $description = $migration['description'] ?? $version;

            $useTransaction = $driver === 'sqlite';
            if ($useTransaction) {
                $pdo->beginTransaction();
            }

            try {
                ($migration['up'])($pdo, $driver);

                $stmt = $pdo->prepare(
                    'INSERT INTO schema_migrations (version, description, applied_at) VALUES (:version, :description, :applied_at)'
                );
                $stmt->execute([
                    'version' => $version,
                    'description' => $description,
                    'applied_at' => gmdate('Y-m-d H:i:s'),
                ]);

                if ($useTransaction) {
                    $pdo->commit();
                }

                $ranNow[] = $version;
            } catch (Throwable $e) {
                if ($useTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                throw new RuntimeException("Migration \"{$version}\" failed: " . $e->getMessage(), 0, $e);
            }
        }

        return $ranNow;
    }
}
