<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create collections table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS collections (
            id VARCHAR(36) PRIMARY KEY,
            finance_document_id VARCHAR(36) NOT NULL,
            customer_id VARCHAR(36) NOT NULL,
            collection_date VARCHAR(10) NOT NULL,
            principal_collected BIGINT NOT NULL DEFAULT 0,
            profit_collected BIGINT NOT NULL DEFAULT 0,
            payment_method VARCHAR(30) NOT NULL,
            bank_account_id VARCHAR(36),
            cheque_number VARCHAR(50),
            cheque_date VARCHAR(10),
            collected_by VARCHAR(36),
            narration VARCHAR(255),
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            deleted_at VARCHAR(30),
            FOREIGN KEY (finance_document_id) REFERENCES finance_documents(id) ON DELETE RESTRICT,
            FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
            FOREIGN KEY (bank_account_id) REFERENCES bank_accounts(id) ON DELETE RESTRICT,
            FOREIGN KEY (collected_by) REFERENCES users(id) ON DELETE RESTRICT
        ){$options}");
    },
];
