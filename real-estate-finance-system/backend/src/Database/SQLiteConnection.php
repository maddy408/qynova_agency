<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

final class SQLiteConnection implements DatabaseConnection
{
    private PDO $pdo;

    public function __construct(string $path, int $busyTimeoutMs = 5000)
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException("Unable to create SQLite data directory: {$directory}");
        }

        $this->pdo = new PDO('sqlite:' . $path);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // Required for referential integrity; SQLite ignores FKs by default.
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        // WAL allows concurrent readers while a writer holds the file, which
        // matters once the desktop app and a backup/report job touch the
        // same database at once.
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = ' . $busyTimeoutMs);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return 'sqlite';
    }
}
