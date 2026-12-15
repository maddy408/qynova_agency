<?php

declare(strict_types=1);

use App\Database\SchemaHelper;

return [
    'description' => 'Create bank_accounts table',
    'up' => function (PDO $pdo, string $driver): void {
        $options = SchemaHelper::tableOptions($driver);
        $pdo->exec("CREATE TABLE IF NOT EXISTS bank_accounts (
            id VARCHAR(36) PRIMARY KEY,
            account_name VARCHAR(150) NOT NULL,
            bank_name VARCHAR(150),
            account_number VARCHAR(50),
            ifsc_code VARCHAR(20),
            opening_balance BIGINT NOT NULL DEFAULT 0,
            current_balance BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            created_at VARCHAR(30) NOT NULL,
            updated_at VARCHAR(30) NOT NULL
        ){$options}");
    },
];
