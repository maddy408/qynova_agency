<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create audit_logs table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (
            id VARCHAR(36) PRIMARY KEY,
            user_id VARCHAR(36),
            action VARCHAR(50) NOT NULL,
            entity_type VARCHAR(50) NOT NULL,
            entity_id VARCHAR(36) NOT NULL,
            old_values TEXT,
            new_values TEXT,
            created_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
        ){$options}");
    },
];
