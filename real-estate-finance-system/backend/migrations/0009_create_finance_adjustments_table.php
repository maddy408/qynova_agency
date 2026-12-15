<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create finance_adjustments table (profit adjustment / additional profit / discount history)',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS finance_adjustments (
            id VARCHAR(36) PRIMARY KEY,
            finance_document_id VARCHAR(36) NOT NULL,
            adjustment_type VARCHAR(30) NOT NULL,
            old_value BIGINT NOT NULL DEFAULT 0,
            new_value BIGINT NOT NULL DEFAULT 0,
            reason VARCHAR(255),
            updated_by VARCHAR(36),
            created_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (finance_document_id) REFERENCES finance_documents(id) ON DELETE RESTRICT,
            FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT
        ){$options}");
    },
];
