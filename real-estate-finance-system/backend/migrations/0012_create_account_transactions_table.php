<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create account_transactions table (bank ledger)',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS account_transactions (
            id VARCHAR(36) PRIMARY KEY,
            bank_account_id VARCHAR(36) NOT NULL,
            transaction_type VARCHAR(30) NOT NULL,
            amount BIGINT NOT NULL,
            reference_type VARCHAR(50),
            reference_id VARCHAR(36),
            narration VARCHAR(255),
            transaction_date VARCHAR(10) NOT NULL,
            created_by VARCHAR(36),
            created_at VARCHAR(30) NOT NULL,
            FOREIGN KEY (bank_account_id) REFERENCES bank_accounts(id) ON DELETE RESTRICT,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
        ){$options}");
    },
];
