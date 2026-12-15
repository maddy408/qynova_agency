<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    // Polymorphic: owner_type is a table name (e.g. 'finance_documents',
    // 'lands', 'customers'), owner_id is that row's id. Keeps one shared
    // attachment store instead of a nullable FK column per table.
    'description' => 'Create attachments table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS attachments (
            id VARCHAR(36) PRIMARY KEY,
            owner_type VARCHAR(50) NOT NULL,
            owner_id VARCHAR(36) NOT NULL,
            file_name VARCHAR(255) NOT NULL,
            file_path VARCHAR(500) NOT NULL,
            file_size BIGINT NOT NULL DEFAULT 0,
            mime_type VARCHAR(100),
            uploaded_by VARCHAR(36),
            created_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE RESTRICT
        ){$options}");
    },
];
