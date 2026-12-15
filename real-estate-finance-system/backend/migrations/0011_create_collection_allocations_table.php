<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create collection_allocations table (how one collection payment splits across principal/profit/discount)',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS collection_allocations (
            id VARCHAR(36) PRIMARY KEY,
            collection_id VARCHAR(36) NOT NULL,
            finance_document_id VARCHAR(36) NOT NULL,
            allocation_type VARCHAR(30) NOT NULL,
            amount BIGINT NOT NULL,
            created_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (collection_id) REFERENCES collections(id) ON DELETE CASCADE,
            FOREIGN KEY (finance_document_id) REFERENCES finance_documents(id) ON DELETE RESTRICT
        ){$options}");
    },
];
