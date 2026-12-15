<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create backup_history table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS backup_history (
            id VARCHAR(36) PRIMARY KEY,
            backup_name VARCHAR(255) NOT NULL,
            backup_type VARCHAR(30) NOT NULL,
            date_from VARCHAR(10),
            date_to VARCHAR(10),
            file_path VARCHAR(500),
            file_size BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'completed',
            created_by VARCHAR(36),
            created_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
        ){$options}");
    },
];
