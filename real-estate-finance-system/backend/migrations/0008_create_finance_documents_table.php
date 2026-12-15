<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create finance_documents table (the Finance/Profit record)',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS finance_documents (
            id VARCHAR(36) PRIMARY KEY,
            customer_id VARCHAR(36) NOT NULL,
            document_number VARCHAR(50) NOT NULL,
            patta_number VARCHAR(50),
            survey_number VARCHAR(50),
            principal_amount BIGINT NOT NULL,
            profit_amount BIGINT NOT NULL DEFAULT 0,
            profit_type VARCHAR(30) NOT NULL DEFAULT 'manual',
            start_date VARCHAR(10) NOT NULL,
            due_date VARCHAR(10),
            payment_method VARCHAR(30),
            bank_account_id VARCHAR(36),
            cheque_number VARCHAR(50),
            cheque_date VARCHAR(10),
            narration VARCHAR(255),
            remarks VARCHAR(255),
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            deleted_at VARCHAR(30),
            UNIQUE (document_number),
            FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE RESTRICT,
            FOREIGN KEY (bank_account_id) REFERENCES bank_accounts(id) ON DELETE RESTRICT
        ){$options}");
    },
];
