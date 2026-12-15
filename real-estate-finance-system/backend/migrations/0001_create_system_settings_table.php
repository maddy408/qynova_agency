<?php

declare(strict_types=1);

return [
    'description' => 'Create system_settings key/value table',
    'up' => function (PDO $pdo, string $driver): void {
        $sql = $driver === 'sqlite'
            ? 'CREATE TABLE IF NOT EXISTS system_settings (
                setting_key TEXT PRIMARY KEY,
                setting_value TEXT,
                updated_at TEXT NOT NULL
              )'
            : 'CREATE TABLE IF NOT EXISTS system_settings (
                setting_key VARCHAR(191) PRIMARY KEY,
                setting_value TEXT,
                updated_at DATETIME NOT NULL
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        $pdo->exec($sql);
    },
];
