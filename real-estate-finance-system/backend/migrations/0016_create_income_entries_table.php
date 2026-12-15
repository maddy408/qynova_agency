<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create income_entries table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS income_entries (
            id VARCHAR(36) PRIMARY KEY,
            category_id VARCHAR(36) NOT NULL,
            entry_date VARCHAR(10) NOT NULL,
            amount BIGINT NOT NULL,
            payment_method VARCHAR(30) NOT NULL,
            bank_account_id VARCHAR(36),
            bill_number VARCHAR(50),
            receipt_number VARCHAR(50),
            narration VARCHAR(255),
            created_by VARCHAR(36),
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL,
            deleted_at VARCHAR(30),
            FOREIGN KEY (category_id) REFERENCES income_categories(id) ON DELETE RESTRICT,
            FOREIGN KEY (bank_account_id) REFERENCES bank_accounts(id) ON DELETE RESTRICT,
            FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
        ){$options}");
    },
];
